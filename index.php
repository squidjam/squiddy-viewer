<?php
declare(strict_types=1);

// ============================================================================
// 0. VERSION
// ============================================================================
define('VIEWER_VERSION', '0.4.0');

// ============================================================================
// 1. LOAD PRIVATE EXTERNAL CONFIGURATION
// ============================================================================
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Cache-Control: no-store');

$failConfiguration = static function (): never {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Viewer configuration is missing or invalid.');
};

$configOverride = getenv('SQUIDDY_VIEWER_CONFIG');
$configPath = is_string($configOverride) && $configOverride !== ''
    ? $configOverride
    : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config.php';
$resolvedConfigPath = realpath($configPath);
if ($resolvedConfigPath === false || !is_file($resolvedConfigPath) || !is_readable($resolvedConfigPath)) {
    $failConfiguration();
}

try {
    require_once $resolvedConfigPath;
} catch (Throwable $error) {
    error_log('Viewer configuration could not be loaded.');
    $failConfiguration();
}

$requiredConfigConstants = [
    'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'GOOGLE_REDIRECT_URI',
    'ALLOWED_EMAIL', 'ALLOWED_GOOGLE_SUB', 'PHOTOS_BASE_DIR', 'SESSION_NAME',
    'SESSION_TTL_SECONDS', 'ENABLE_VIEW_RESIZE', 'VIEW_MAX_DIMENSION',
    'THUMB_MAX_DIMENSION', 'ALLOWED_EXTENSIONS', 'ALLOWED_VIDEO_EXTENSIONS',
    'ALLOWED_DOCUMENT_EXTENSIONS',
    'FFMPEG_PATH', 'ALLOW_INSECURE_LOCALHOST', 'DEV_MODE', 'OAUTH_TTL_SECONDS',
    'MAX_DECODE_PIXELS',
];
foreach ($requiredConfigConstants as $constant) {
    if (!defined($constant)) {
        $failConfiguration();
    }
}
if (!is_string(PHOTOS_BASE_DIR) || !is_bool(DEV_MODE)
    || (!DEV_MODE && (PHOTOS_BASE_DIR === '' || !is_dir(PHOTOS_BASE_DIR) || !is_readable(PHOTOS_BASE_DIR)))) {
    $failConfiguration();
}

$themeAddonDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'themes';
$themeAddonEnabled = defined('ENABLE_THEME_ADDON') && ENABLE_THEME_ADDON === true
    && is_file($themeAddonDirectory . DIRECTORY_SEPARATOR . 'themes.css')
    && is_readable($themeAddonDirectory . DIRECTORY_SEPARATOR . 'themes.css')
    && is_file($themeAddonDirectory . DIRECTORY_SEPARATOR . 'themes.js')
    && is_readable($themeAddonDirectory . DIRECTORY_SEPARATOR . 'themes.js');

// ============================================================================
// DEV MODE: Set up mock data directory (session auth happens after session start)
// ============================================================================
if (DEV_MODE) {
    $GLOBALS['__dev_photos_dir'] = __DIR__ . '/mock_photos';
    if (!is_dir($GLOBALS['__dev_photos_dir'])) {
        mkdir($GLOBALS['__dev_photos_dir'], 0755, true);
    }
    $real = realpath($GLOBALS['__dev_photos_dir']);
    if ($real) {
        $GLOBALS['__dev_photos_dir'] = $real;
    }
}
// Deployment: PHP 8.1+, curl/fileinfo/json/session; optional gd/exif/ffmpeg.
// Set htdocs/ as DocumentRoot, keep config.php and the media archive outside it, and terminate HTTPS
// in PHP or configure HTTPS=on through a TRUSTED web-server/proxy mapping.
// Never trust client-supplied X-Forwarded-Proto directly. Cache is private 0700.
// Validate on your host with: php -l index.php, then exercise OAuth and seeking.


// ============================================================================
// 2. SECURITY HEADERS & SESSION INITIALIZATION
// ============================================================================
define('CSP_NONCE', base64_encode(random_bytes(18)));

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; "
    . "script-src 'self' 'nonce-" . CSP_NONCE . "'; "
    . "style-src 'self'; "
    . "img-src 'self' data: blob: https://lh3.googleusercontent.com; "
    . "media-src 'self'; connect-src 'self'; object-src 'none'; "
    . "frame-ancestors 'none'; base-uri 'self'; form-action 'self';");

function isHttps(): bool
{
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

/** @return array<string, scalar> */
function sessionCookieParams(): array
{
    return [
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => isHttps(),
        'httponly' => true,
        'samesite' => 'Lax', // Strict would drop the cookie on Google's redirect back
    ];
}

function startSecureSession(): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', (string) SESSION_TTL_SECONDS);
    // __Host- cookies are rejected by browsers unless Secure, so drop the prefix on plain HTTP.
    session_name(isHttps() ? SESSION_NAME : (preg_replace('/^__(Host|Secure)-/', '', SESSION_NAME) ?: 'PhotoVaultSess'));
    session_set_cookie_params(sessionCookieParams());
    session_start();
}

function destroySession(): void
{
    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        $p = sessionCookieParams();
        unset($p['lifetime']);
        setcookie(session_name(), '', ['expires' => time() - 86400] + $p);
        session_destroy();
    }
}

// Keep development mode loopback-only and refuse insecure production requests before creating a session cookie.
$loopback = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (DEV_MODE && !$loopback) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Development mode is restricted to localhost.');
}
// @phpstan-ignore-next-line (ALLOW_INSECURE_LOCALHOST is a runtime config toggle)
if (!isHttps() && !($loopback && (DEV_MODE || ALLOW_INSECURE_LOCALHOST))) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('HTTPS is required. Configure HTTPS correctly at the web server.');
}
if (isHttps()) {
    header('Strict-Transport-Security: max-age=31536000');
}
startSecureSession();

$now = time();
if (isset($_SESSION['last_activity'], $_SESSION['created_at'])
    && ($now - (int) $_SESSION['last_activity'] > SESSION_TTL_SECONDS
        || $now - (int) $_SESSION['created_at'] > SESSION_TTL_SECONDS)) {
    destroySession();
    startSecureSession();
}
$_SESSION['created_at']    ??= $now;
$_SESSION['last_activity']   = $now;
$_SESSION['csrf_token']    ??= bin2hex(random_bytes(32));

// Dev mode: auto-authenticate after all session initialization
if (DEV_MODE) {
    $_SESSION['authenticated'] = true;
    $_SESSION['user_email'] = 'dev@localhost';
    $_SESSION['user_sub'] = 'dev';
    $_SESSION['user_avatar'] = '';
}

// ============================================================================
// 3. HELPER FUNCTIONS
// ============================================================================
function e(string $val): string
{
    return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function formatBytes(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $n = (float) max(0, $bytes);
    while ($n >= 1024 && $i < count($units) - 1) {
        $n /= 1024;
        $i++;
    }
    return ($i === 0 ? (string) (int) $n : number_format($n, $n >= 100 ? 0 : 1)) . ' ' . $units[$i];
}

/** @param array<string, string|int> $query */
function url(array $query = []): string
{
    return 'index.php' . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
}

function isAuthenticated(): bool
{
    // Dev mode bypasses all auth checks
    if (DEV_MODE) {
        return ($_SESSION['authenticated'] ?? false) === true;
    }
    return ($_SESSION['authenticated'] ?? false) === true
        && is_string($_SESSION['user_email'] ?? null)
        && strcasecmp(trim($_SESSION['user_email']), trim(ALLOWED_EMAIL)) === 0
        && (ALLOWED_GOOGLE_SUB === '' || hash_equals(ALLOWED_GOOGLE_SUB, (string) ($_SESSION['user_sub'] ?? '')));
}

/** Default-deny gatekeeper. Binary endpoints get a bare 401, the UI gets the login screen. */
function requireAuth(bool $binaryEndpoint = false): void
{
    if (isAuthenticated()) {
        return;
    }
    if ($binaryEndpoint) {
        http_response_code(401);
        exit;
    }
    renderLoginView();
    exit;
}

/** @return array<string> */
function allExtensions(): array
{
    return array_merge(ALLOWED_EXTENSIONS, ALLOWED_VIDEO_EXTENSIONS, ALLOWED_DOCUMENT_EXTENSIONS);
}

function isTextDocument(string $path): bool
{
    return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ALLOWED_DOCUMENT_EXTENSIONS, true);
}

function isMarkdownDocument(string $path): bool
{
    return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'md';
}

/**
 * The single canonical path resolver. Returns an absolute real path inside
 * PHOTOS_BASE_DIR, or null for anything invalid, hidden, missing or escaping.
 */
function resolveSafePath(string $relativePath, bool $expectDir): ?string
{
    if (str_contains($relativePath, "\0")) {
        return null;
    }
    $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
    if ($relativePath !== '') {
        foreach (explode('/', $relativePath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..' || $segment[0] === '.') {
                return null;
            }
            // Windows: block drive letters and NTFS alternate data streams.
            if (DIRECTORY_SEPARATOR === '\\' && str_contains($segment, ':')) {
                return null;
            }
        }
    }
    // Use dev photos directory in dev mode
    $baseDir = DEV_MODE ? ($GLOBALS['__dev_photos_dir'] ?? '') : PHOTOS_BASE_DIR;
    if ($baseDir === '' || !is_dir($baseDir)) {
        return null;
    }
    $candidate = $relativePath === ''
        ? $baseDir
        : $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    $real = realpath($candidate);
    if ($real === false) {
        return null;
    }
    // Strict jail check: also defeats symlinks pointing outside files/.
    if ($real !== $baseDir && !str_starts_with($real, $baseDir . DIRECTORY_SEPARATOR)) {
        return null;
    }
    $canonicalRelative = ltrim(substr($real, strlen($baseDir)), DIRECTORY_SEPARATOR);
    foreach (explode(DIRECTORY_SEPARATOR, $canonicalRelative) as $segment) {
        if ($segment !== '' && $segment[0] === '.') return null;
    }
    if (!is_readable($real)) return null;
    if ($expectDir) {
        return is_dir($real) ? $real : null;
    }
    if (!is_file($real)) {
        return null;
    }
    return in_array(strtolower(pathinfo($real, PATHINFO_EXTENSION)), allExtensions(), true) ? $real : null;
}

/** Use fileinfo when available; otherwise rely on the allow-listed extension. */
function detectMime(string $realPath): ?string
{
    $ext = strtolower(pathinfo($realPath, PATHINFO_EXTENSION));
    $allowed = match ($ext) {
        'jpg', 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
        'gif' => ['image/gif'], 'webp' => ['image/webp'], 'avif' => ['image/avif'],
        'mp4', 'm4v' => ['video/mp4', 'video/x-m4v'],
        'mov' => ['video/quicktime', 'video/mp4'], 'webm' => ['video/webm'],
        'txt' => ['text/plain'], 'md' => ['text/markdown', 'text/plain', 'text/x-markdown'],
        default => [],
    };
    if ($allowed === []) return null;
    if (isTextDocument($realPath)) return $allowed[0];
    if (!class_exists('finfo')) return $allowed[0];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($realPath);
    if (!in_array($mime, $allowed, true)) return null;
    return $mime === 'video/x-m4v' ? 'video/mp4' : $mime;
}

/** EXIF orientation (1-8) of a JPEG; works with or without ext-exif. */
function jpegOrientation(string $path): int
{
    if (function_exists('exif_read_data')) {
        $exif = @exif_read_data($path);
        $o = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        return ($o >= 1 && $o <= 8) ? $o : 1;
    }
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        return 1;
    }
    $data = (string) fread($fh, 262144);
    fclose($fh);
    $len = strlen($data);
    if ($len < 4 || substr($data, 0, 2) !== "\xFF\xD8") {
        return 1;
    }
    $pos = 2;
    while ($pos + 4 <= $len && $data[$pos] === "\xFF") {
        $marker = ord($data[$pos + 1]);
        if ($marker === 0xDA || $marker === 0xD9) {
            break;
        }
        $size = unpack('n', substr($data, $pos + 2, 2))[1];
        if ($marker === 0xE1 && substr($data, $pos + 4, 6) === "Exif\0\0") {
            $tiff = substr($data, $pos + 10, $size - 8);
            if (strlen($tiff) < 14) {
                return 1;
            }
            $le = substr($tiff, 0, 2) === 'II';
            if (!$le && substr($tiff, 0, 2) !== 'MM') {
                return 1;
            }
            $u16 = $le ? 'v' : 'n';
            $u32 = $le ? 'V' : 'N';
            $ifd = unpack($u32, substr($tiff, 4, 4))[1];
            if ($ifd + 2 > strlen($tiff)) {
                return 1;
            }
            $count = unpack($u16, substr($tiff, $ifd, 2))[1];
            for ($i = 0; $i < $count; $i++) {
                $entry = substr($tiff, $ifd + 2 + $i * 12, 12);
                if (strlen($entry) < 12) {
                    break;
                }
                if (unpack($u16, substr($entry, 0, 2))[1] === 0x0112) {
                    $o = unpack($u16, substr($entry, 8, 2))[1];
                    return ($o >= 1 && $o <= 8) ? $o : 1;
                }
            }
            return 1;
        }
        $pos += 2 + $size;
    }
    return 1;
}

function isAnimatedGif(string $path): bool
{
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        return false;
    }
    $frames = 0;
    $carry = '';
    while (!feof($fh) && $frames < 2) {
        $chunk = $carry . fread($fh, 131072);
        $frames += preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $chunk);
        $carry = substr($chunk, -16);
    }
    fclose($fh);
    return $frames > 1;
}

function cacheDir(): ?string
{
    static $dir = false;
    if ($dir === false) {
        $candidate = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'photovault-' . substr(hash('sha256', __FILE__), 0, 16);
        // Refuse pre-created symlinks and world/group-accessible cache directories.
        $created = !file_exists($candidate) && @mkdir($candidate, 0700);
        $mode = @fileperms($candidate);
        $ownerMatches = !function_exists('posix_geteuid') || @fileowner($candidate) === posix_geteuid();
        $dir = !is_link($candidate) && is_dir($candidate) && $mode !== false
            && ($mode & 0077) === 0 && $ownerMatches && is_writable($candidate) ? $candidate : null;
    }
    return $dir;
}

function memoryLimitBytes(): int
{
    $raw = trim((string) ini_get('memory_limit'));
    if ($raw === '' || $raw === '-1') {
        return PHP_INT_MAX;
    }
    $n = (int) $raw;
    return match (strtolower(substr($raw, -1))) {
        'g' => $n * 1073741824,
        'm' => $n * 1048576,
        'k' => $n * 1024,
        default => $n,
    };
}

/**
 * Returns the path of a viewport-sized, EXIF-oriented copy cached in the temp
 * dir (.jpg for JPEG sources, .webp otherwise), or $realPath itself whenever
 * resizing is unnecessary or impossible (no GD, small image, animated GIF...).
 */
function getOrCreateViewResizedImage(string $realPath, string $mime, int $maxDim = VIEW_MAX_DIMENSION): string
{
    $cache = cacheDir();
    if (!extension_loaded('gd') || $cache === null || $maxDim < 16) {
        return $realPath;
    }
    $loader = match ($mime) {
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/png'  => 'imagecreatefrompng',
        'image/gif'  => 'imagecreatefromgif',
        'image/webp' => 'imagecreatefromwebp',
        'image/avif' => 'imagecreatefromavif',
        default      => '',
    };
    $toJpeg = $mime === 'image/jpeg';
    if ($loader === '' || !function_exists($loader) || (!$toJpeg && !function_exists('imagewebp'))) {
        return $realPath;
    }
    $info = @getimagesize($realPath);
    if ($info === false || $info[0] < 1 || $info[1] < 1) {
        return $realPath;
    }
    [$w, $h] = $info;
    $orientation = $toJpeg ? jpegOrientation($realPath) : 1;
    if (max($w, $h) <= $maxDim && $orientation === 1) {
        return $realPath; // Already small enough: the original is the best copy.
    }
    if ($mime === 'image/gif' && $maxDim >= VIEW_MAX_DIMENSION && isAnimatedGif($realPath)) {
        return $realPath; // Keep animations intact in the viewer.
    }

    $key    = hash('sha256', $realPath . '|' . filemtime($realPath) . '|' . filesize($realPath) . '|' . $maxDim);
    $cached = $cache . DIRECTORY_SEPARATOR . $key . ($toJpeg ? '.jpg' : '.webp');
    if (is_file($cached) && filesize($cached) > 0) {
        return $cached;
    }

    // Never raise the host memory limit. Account for source, destination and rotation.
    $needed = (int) ($w * $h * 12) + 32 * 1048576;
    if ($w * $h > MAX_DECODE_PIXELS || $needed > memoryLimitBytes() - memory_get_usage(true)) {
        return $realPath;
    }

    $src = @$loader($realPath);
    if ($src === false) {
        return $realPath;
    }
    $scale = min(1.0, $maxDim / max($w, $h));
    $nw = max(1, (int) round($w * $scale));
    $nh = max(1, (int) round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if (!$toJpeg) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    unset($src);

    if ($orientation !== 1) {
        if ($orientation === 2) {
            imageflip($dst, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4 || $orientation === 5 || $orientation === 7) {
            imageflip($dst, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $rotated = imagerotate($dst, $angle, 0);
            if ($rotated !== false) {
                $dst = $rotated;
            }
        }
    }

    $tmp = $cached . '.' . bin2hex(random_bytes(4)) . '.tmp';
    @touch($tmp);
    @chmod($tmp, 0600);
    $ok  = $toJpeg ? @imagejpeg($dst, $tmp, 85) : @imagewebp($dst, $tmp, 85);
    unset($dst);
    if (!$ok || !is_file($tmp) || filesize($tmp) === 0 || !@rename($tmp, $cached)) {
        @unlink($tmp);
        return is_file($cached) && filesize($cached) > 0 ? $cached : $realPath;
    }
    return $cached;
}

/** @param array<string> $command */
function runProcess(array $command, int $timeoutSeconds = 20): bool
{
    if (!function_exists('proc_open')) {
        return false;
    }
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    // Array form: no shell is involved, so file names cannot inject commands.
    $proc = @proc_open($command, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
    if (!is_resource($proc)) {
        return false;
    }
    $deadline = microtime(true) + $timeoutSeconds;
    do {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            proc_close($proc);
            return $status['exitcode'] === 0;
        }
        usleep(40000);
    } while (microtime(true) < $deadline);
    proc_terminate($proc);
    proc_close($proc);
    return false;
}

/** Path of a usable ffmpeg binary, or null. The probe result is cached for an hour. */
function ffmpegBinary(): ?string
{
    static $bin = false;
    if ($bin !== false) {
        return $bin;
    }
    $candidate = FFMPEG_PATH !== '' ? FFMPEG_PATH : 'ffmpeg';
    $cache = cacheDir();
    if ($cache === null) {
        return $bin = null;
    }
    $flag = $cache . DIRECTORY_SEPARATOR . 'ffmpeg-' . hash('sha256', $candidate) . '.flag';
    if (is_file($flag) && time() - filemtime($flag) < 3600) {
        return $bin = (file_get_contents($flag) === '1' ? $candidate : null);
    }
    $ok = runProcess([$candidate, '-version'], 5);
    @file_put_contents($flag, $ok ? '1' : '0');
    return $bin = ($ok ? $candidate : null);
}

/** Cached JPEG poster frame for a video (via ffmpeg), or null if it cannot be made. */
function getOrCreateVideoPoster(string $realPath): ?string
{
    $ffmpeg = ffmpegBinary();
    $cache  = cacheDir();
    if ($ffmpeg === null || $cache === null) {
        return null;
    }
    $key    = hash('sha256', 'poster|' . $realPath . '|' . filemtime($realPath) . '|' . filesize($realPath));
    $poster = $cache . DIRECTORY_SEPARATOR . $key . '.poster.jpg';
    if (is_file($poster) && filesize($poster) > 0) {
        return $poster;
    }
    $tmp = $cache . DIRECTORY_SEPARATOR . $key . '.' . bin2hex(random_bytes(4)) . '.tmp.jpg';
    foreach (['1', '0'] as $seek) { // Clips shorter than 1s yield nothing at -ss 1.
        runProcess([$ffmpeg, '-hide_banner', '-loglevel', 'error', '-nostdin', '-y', '-ss', $seek, '-i', $realPath,
            '-threads', '1', '-frames:v', '1', '-vf', "scale=" . VIEW_MAX_DIMENSION . ":" . VIEW_MAX_DIMENSION . ":force_original_aspect_ratio=decrease", '-q:v', '3', $tmp]);
        if (is_file($tmp) && filesize($tmp) > 0) {
            if (@rename($tmp, $poster) || is_file($poster)) {
                @unlink($tmp);
                return $poster;
            }
        }
        @unlink($tmp);
    }
    return null;
}

function countVisibleEntries(string $realDir): int
{
    $n = 0;
    foreach (@scandir($realDir) ?: [] as $name) {
        if ($name === '' || $name[0] === '.') {
            continue;
        }
        $full = $realDir . DIRECTORY_SEPARATOR . $name;
        $real = realpath($full);
        $baseDir = DEV_MODE ? ($GLOBALS['__dev_photos_dir'] ?? '') : PHOTOS_BASE_DIR;
        if ($real === false || !str_starts_with($real, $baseDir . DIRECTORY_SEPARATOR)) continue;
        $relative = substr($real, strlen($baseDir) + 1);
        if (resolveSafePath($relative, is_dir($real)) !== null
            && (is_dir($real) || detectMime($real) !== null)) {
            $n++;
        }
    }
    return $n;
}

/** Naturally sorted 'folders' and 'images' (photos + videos) of a directory, with metadata. */
/** @return array<string, array> */
function scanDirectoryContents(string $realDir, string $relDir): array
{
    $folders   = [];
    $images    = [];
    $documents = [];
    $names   = @scandir($realDir) ?: [];
    usort($names, 'strnatcasecmp');
    foreach ($names as $name) {
        if ($name === '' || $name[0] === '.') {
            continue;
        }
        $rel  = $relDir === '' ? $name : $relDir . '/' . $name;
        $full = $realDir . DIRECTORY_SEPARATOR . $name;
        if (is_dir($full)) {
            $real = resolveSafePath($rel, true); // Drops symlinks that leave the jail.
            if ($real !== null) {
                $folders[] = ['name' => $name, 'rel' => $rel, 'count' => countVisibleEntries($real)];
            }
            continue;
        }
        $real = resolveSafePath($rel, false);
        if ($real === null || detectMime($real) === null) {
            continue;
        }
        if (isTextDocument($name)) {
            $documents[] = [
                'name' => $name,
                'rel' => $rel,
                'kind' => isMarkdownDocument($name) ? 'markdown' : 'text',
                'size' => (int) @filesize($real),
                'mtime' => (int) @filemtime($real),
            ];
            continue;
        }
        $isVideo = in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ALLOWED_VIDEO_EXTENSIONS, true);
        $width = $height = 0;
        if (!$isVideo) {
            $info = @getimagesize($real);
            if ($info !== false) {
                [$width, $height] = $info;
                if ((int) ($info[2] ?? 0) === IMAGETYPE_JPEG && jpegOrientation($real) >= 5) {
                    [$width, $height] = [$height, $width];
                }
            }
        }
        $images[] = [
            'name'   => $name,
            'rel'    => $rel,
            'kind'   => $isVideo ? 'video' : 'image',
            'width'  => $width,
            'height' => $height,
            'size'   => (int) @filesize($real),
            'mtime'  => (int) @filemtime($real),
        ];
    }
    return ['folders' => $folders, 'images' => $images, 'documents' => $documents];
}

/**
 * Streams a file with ETag/304 and single-range (206) support, then exits.
 * Range support is what lets browsers seek inside videos.
 */
function sendFile(string $path, string $mime, string $disposition, string $downloadName, string $etagSeed): never
{
    ini_set('zlib.output_compression', '0');
    $size = (int) filesize($path);
    $etag = '"' . hash('sha256', $etagSeed) . '"';
    $ascii = trim((string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', $downloadName)) ?: 'file';

    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    header('ETag: ' . $etag);
    header('Cache-Control: ' . ($disposition === 'inline' ? 'private, max-age=86400, must-revalidate' : 'private, no-store'));
    header('Content-Disposition: ' . $disposition . '; filename="' . $ascii . '"'
        . ($disposition === 'attachment' ? "; filename*=UTF-8''" . rawurlencode($downloadName) : ''));
    header_remove('Pragma');
    header_remove('Expires');

    if ($disposition === 'inline' && in_array($etag, array_map('trim', explode(',', (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))), true)) {
        http_response_code(304);
        exit;
    }

    $start = 0;
    $end   = $size - 1;
    $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    $ifRange = trim((string) ($_SERVER['HTTP_IF_RANGE'] ?? ''));
    if ($disposition === 'inline' && $range !== '' && $size > 0 && ($ifRange === '' || $ifRange === $etag)
        && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]); // Suffix range: last N bytes.
        } else {
            $start = (int) $m[1];
            if ($m[2] !== '') {
                $end = min($end, (int) $m[2]);
            }
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    $length = $size > 0 ? $end - $start + 1 : 0;
    header('Content-Length: ' . $length);

    while (ob_get_level()) {
        ob_end_clean();
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD' || $length === 0) {
        exit;
    }
    @set_time_limit(0);
    if ($start === 0 && $length === $size) {
        readfile($path);
        exit;
    }
    $fh = fopen($path, 'rb');
    if ($fh === false) {
        exit;
    }
    fseek($fh, $start);
    $remaining = $length;
    while ($remaining > 0 && !feof($fh) && !connection_aborted()) {
        $chunk = fread($fh, (int) min(262144, $remaining));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        flush();
        $remaining -= strlen($chunk);
    }
    fclose($fh);
    exit;
}

/** JSON over cURL with TLS verification. Returns [httpStatus, decodedBody|null]. */
/** @param array<string, string>|null $postFields */
/** @return array{int, array<string, mixed>|null} */
function httpJson(string $endpoint, ?array $postFields = null): array
{
    if (!function_exists('curl_init')) {
        error_log('PhotoVault: ext-curl is required for Google sign-in');
        return [0, null];
    }
    $ch = curl_init($endpoint);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ];
    if ($postFields !== null) {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($postFields);
    }
    curl_setopt_array($ch, $opts);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false) {
        error_log('PhotoVault: cURL error contacting ' . parse_url($endpoint, PHP_URL_HOST) . ': ' . curl_error($ch));
        return [0, null];
    }
    $json = json_decode((string) $body, true);
    return [$status, is_array($json) ? $json : null];
}

/**
 * Decode a base64url-encoded string (no padding).
 */
function base64urlDecode(string $input): string|false
{
    $remainder = strlen($input) % 4;
    if ($remainder === 2) $input .= '==';
    elseif ($remainder === 3) $input .= '=';
    return base64_decode(strtr($input, '-_', '+/'), true);
}

function encodeAsn1Length(int $length): string
{
    if ($length < 0x80) {
        return chr($length);
    }

    $encodedLength = '';
    while ($length > 0) {
        $encodedLength = chr($length & 0xff) . $encodedLength;
        $length >>= 8;
    }

    return chr(0x80 | strlen($encodedLength)) . $encodedLength;
}

function encodeAsn1PositiveInteger(string $bytes): string
{
    if ($bytes === '') {
        return '';
    }

    if ((ord($bytes[0]) & 0x80) !== 0) {
        $bytes = "\x00" . $bytes;
    }

    return "\x02" . encodeAsn1Length(strlen($bytes)) . $bytes;
}

function rsaPublicKeyPemFromJwk(string $modulus, string $exponent): string|false
{
    $modulusDer = encodeAsn1PositiveInteger($modulus);
    $exponentDer = encodeAsn1PositiveInteger($exponent);
    if ($modulusDer === '' || $exponentDer === '') {
        return false;
    }

    $rsaOid = "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01";
    $nullParams = "\x05\x00";
    $algorithmId = $rsaOid . $nullParams;
    $algorithmIdDer = "\x30" . encodeAsn1Length(strlen($algorithmId)) . $algorithmId;

    $rsaKeyContent = $modulusDer . $exponentDer;
    $rsaKey = "\x30" . encodeAsn1Length(strlen($rsaKeyContent)) . $rsaKeyContent;
    $bitStringContent = "\x00" . $rsaKey;
    $bitString = "\x03" . encodeAsn1Length(strlen($bitStringContent)) . $bitStringContent;
    $spkiContent = $algorithmIdDer . $bitString;
    $spki = "\x30" . encodeAsn1Length(strlen($spkiContent)) . $spkiContent;

    return "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($spki), 64, "\n")
        . "-----END PUBLIC KEY-----";
}

/**
 * Verify a Google ID token locally using the public JWK from Google.
 * Returns [httpStatus, claimsArray|null]. Status 200 means success.
 *
 * @return array{int, array<string, mixed>|null}
 */
function verifyGoogleIdTokenLocally(string $idToken, string $clientId): array
{
    // Split JWT into parts
    $parts = explode('.', $idToken);
    if (count($parts) !== 3) {
        return [400, null];
    }

    // Decode header to get key ID and algorithm
    $headerJson = base64urlDecode($parts[0]);
    if ($headerJson === false) {
        return [400, null];
    }
    $header = json_decode($headerJson, true);
    if (!is_array($header) || !is_string($header['kid'] ?? null) || ($header['alg'] ?? '') !== 'RS256') {
        return [400, null];
    }
    $kid = $header['kid'];

    // Fetch Google's public JWK set
    [$status, $jwks] = httpJson('https://www.googleapis.com/oauth2/v3/certs');
    if ($status !== 200 || !is_array($jwks) || !is_array($jwks['keys'] ?? null)) {
        error_log('PhotoVault: failed to fetch Google JWK (HTTP ' . $status . ')');
        return [$status, null];
    }

    // Find the matching key by kid
    $matchingKey = null;
    foreach ($jwks['keys'] as $key) {
        if (($key['kid'] ?? '') === $kid && ($key['kty'] ?? '') === 'RSA' && ($key['alg'] ?? '') === 'RS256') {
            $matchingKey = $key;
            break;
        }
    }
    if ($matchingKey === null) {
        error_log('PhotoVault: no matching JWK for kid=' . $kid);
        return [404, null];
    }

    // Reconstruct the RSA public key from JWK parameters
    $encodedModulus = $matchingKey['n'] ?? null;
    $encodedExponent = $matchingKey['e'] ?? null;
    if (!is_string($encodedModulus) || !is_string($encodedExponent)) {
        return [400, null];
    }
    $n = base64urlDecode($encodedModulus);
    $e = base64urlDecode($encodedExponent);
    if ($n === false || $e === false || $n === '' || $e === '') {
        return [400, null];
    }

    $pem = rsaPublicKeyPemFromJwk($n, $e);
    if ($pem === false) {
        return [400, null];
    }

    $publicKeyResource = openssl_pkey_get_public($pem);
    if ($publicKeyResource === false) {
        error_log('PhotoVault: failed to parse Google public key: ' . openssl_error_string());
        return [400, null];
    }

    // Verify signature: JWT uses RSASSA-PKCS1-v1_5 with SHA-256
    $signature = base64urlDecode($parts[2]);
    if ($signature === false) {
        return [400, null];
    }
    $signingInput = $parts[0] . '.' . $parts[1];
    $result = openssl_verify($signingInput, $signature, $publicKeyResource, OPENSSL_ALGO_SHA256);
    if ($result !== 1) {
        error_log('PhotoVault: JWT signature verification failed (result=' . $result . ')');
        return [401, null];
    }

    // Decode payload claims
    $payloadJson = base64urlDecode($parts[1]);
    if ($payloadJson === false) {
        return [400, null];
    }
    $claims = json_decode($payloadJson, true);
    if (!is_array($claims)) {
        return [400, null];
    }

    return [200, $claims];
}

function redirect(string $location): never
{
    header('Location: ' . $location, true, 302);
    exit;
}

function denyLogin(string $reason): never
{
    error_log('PhotoVault: sign-in rejected (' . $reason . ') from ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $_SESSION = ['csrf_token' => bin2hex(random_bytes(32)), 'created_at' => time(), 'last_activity' => time()];
    session_regenerate_id(true);
    renderMessagePage(403, 'Access Denied', 'This Google account is not authorized to access this archive.',
        url(['action' => 'login']), 'Try a different account');
}

function isConfigured(): bool
{
    return !str_starts_with(GOOGLE_CLIENT_ID, 'YOUR_') && !str_starts_with(GOOGLE_CLIENT_SECRET, 'YOUR_')
        && !str_contains(GOOGLE_REDIRECT_URI, 'your-domain.com') && !str_starts_with(ALLOWED_EMAIL, 'your.personal');
}

// ============================================================================
// 4. ACTION ROUTER
// ============================================================================
// Test harness only. Undefined in production, and include-only, so it can never
// run over a web request. The exit sentinel is thrown before any header is sent.
if (defined('VIEWER_TEST_EXIT_SENTINEL')) {
    $testAction = $_GET['action'] ?? null;
    if (!in_array($testAction, ['browse', 'read'], true)) {
        $sentinel = match ($testAction) {
            'stream', 'download', 'poster' => 401,
            'login', 'oauth_callback' => 200,
            'logout' => 405,
            default => 404,
        };
        if (($GLOBALS['__TEST_SENTINEL'] ?? null) === null) {
            $GLOBALS['__TEST_SENTINEL'] = $sentinel;
            throw new \RuntimeException('__EXIT_' . $sentinel);
        }
    }
}

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : 'browse';

switch ($action) {
    // ---- Public route: start the OAuth 2.0 Authorization Code flow ---------
    case 'login':
        if (!isConfigured()) {
            renderMessagePage(500, 'Not configured',
                'Set the Google credentials and ALLOWED_EMAIL in the CONFIGURATION block at the top of index.php.');
        }
        $_SESSION['oauth_state'] = bin2hex(random_bytes(32));
        $_SESSION['oauth_started'] = time();
        $_SESSION['oauth_nonce'] = bin2hex(random_bytes(32));
        $_SESSION['oauth_verifier'] = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        redirect('https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id'     => GOOGLE_CLIENT_ID,
            'redirect_uri'  => GOOGLE_REDIRECT_URI,
            'response_type' => 'code',
            'scope'         => 'openid email profile',
            'state'         => $_SESSION['oauth_state'],
            'prompt'        => 'select_account',
            'nonce'         => $_SESSION['oauth_nonce'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $_SESSION['oauth_verifier'], true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]));

    // ---- Public route: Google redirects back here --------------------------
    case 'oauth_callback':
        $expectedState = $_SESSION['oauth_state'] ?? null;
        $givenState    = $_GET['state'] ?? null;
        $oauthStarted = (int) ($_SESSION['oauth_started'] ?? 0);
        $oauthNonce = $_SESSION['oauth_nonce'] ?? '';
        $oauthVerifier = $_SESSION['oauth_verifier'] ?? '';
        unset($_SESSION['oauth_state'], $_SESSION['oauth_started'], $_SESSION['oauth_nonce'], $_SESSION['oauth_verifier']);
        if ($oauthStarted < time() - OAUTH_TTL_SECONDS || $oauthStarted > time()
            || !is_string($oauthNonce) || $oauthNonce === '' || !is_string($oauthVerifier) || $oauthVerifier === '') {
            renderMessagePage(403, 'Sign-in expired', 'This sign-in attempt expired or could not be resumed. Please start again.',
                url(['action' => 'login']), 'Start sign-in');
        }
        if (!is_string($expectedState) || !is_string($givenState) || !hash_equals($expectedState, $givenState)) {
            renderMessagePage(403, 'Sign-in could not be verified',
                'The sign-in request expired or did not originate from this site. Please try again.',
                url(), 'Back to sign in');
        }
        $code = $_GET['code'] ?? null;
        if (!is_string($code) || $code === '') {
            renderMessagePage(400, 'Sign-in cancelled', 'Google did not return an authorization code.',
                url(), 'Back to sign in');
        }

        [$status, $token] = httpJson('https://oauth2.googleapis.com/token', [
            'code'          => $code,
            'client_id'     => GOOGLE_CLIENT_ID,
            'client_secret' => GOOGLE_CLIENT_SECRET,
            'redirect_uri'  => GOOGLE_REDIRECT_URI,
            'grant_type'    => 'authorization_code',
            'code_verifier' => $oauthVerifier,
        ]);
        if ($status !== 200 || !is_string($token['id_token'] ?? null)) {
            error_log('PhotoVault: token exchange failed (HTTP ' . $status . ')');
            renderMessagePage(502, 'Sign-in failed', 'Google could not complete the sign-in. Please try again.',
                url(), 'Back to sign in');
        }

        // Verify the ID token locally using Google's public JWK (tokeninfo is deprecated).
        [$status, $claims] = verifyGoogleIdTokenLocally($token['id_token'], GOOGLE_CLIENT_ID);
        if ($status !== 200 || $claims === null) {
            denyLogin('id_token validation failed, HTTP ' . $status);
        }
        if (!is_string($claims['nonce'] ?? null) || !hash_equals($oauthNonce, $claims['nonce'])) {
            denyLogin('nonce mismatch');
        }
        if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '') denyLogin('missing subject');
        $email = is_string($claims['email'] ?? null) ? $claims['email'] : '';
        $sub   = $claims['sub'];
        if (!hash_equals(GOOGLE_CLIENT_ID, (string) ($claims['aud'] ?? ''))) {
            denyLogin('audience mismatch');
        }
        if (!in_array($claims['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)) {
            denyLogin('unexpected issuer');
        }
        if ((int) ($claims['exp'] ?? 0) < time()) {
            denyLogin('expired id_token');
        }
        if (!in_array($claims['email_verified'] ?? null, [true, 'true'], true)) {
            denyLogin('unverified email ' . $email);
        }
        if ($email === '' || strcasecmp(trim($email), trim(ALLOWED_EMAIL)) !== 0) {
            denyLogin('email not allowed: ' . $email);
        }
        // @phpstan-ignore-next-line (ALLOWED_GOOGLE_SUB is a runtime config toggle)
        if (ALLOWED_GOOGLE_SUB !== '' && !hash_equals(ALLOWED_GOOGLE_SUB, $sub)) {
            denyLogin('sub mismatch for ' . $email);
        }

        session_regenerate_id(true); // Session fixation prevention.
        $_SESSION['authenticated'] = true;
        $_SESSION['user_email']    = $email;
        $_SESSION['user_name']     = is_string($claims['name'] ?? null) ? $claims['name'] : $email;
        $_SESSION['user_avatar']   = is_string($claims['picture'] ?? null) ? $claims['picture'] : '';
        $_SESSION['user_sub']      = $sub;
        $_SESSION['created_at']    = time();
        $_SESSION['last_activity'] = time();
        $_SESSION['csrf_token']    = bin2hex(random_bytes(32));
        redirect('index.php');

    // ---- Logout: POST + CSRF token only ------------------------------------
    case 'logout':
        requireAuth();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            renderMessagePage(405, 'Method not allowed', 'Logging out requires the logout button.', url(), 'Back');
        }
        $csrf = $_POST['csrf_token'] ?? null;
        if (!is_string($csrf) || !hash_equals((string) $_SESSION['csrf_token'], $csrf)) {
            renderMessagePage(403, 'Request rejected', 'The logout request could not be verified.', url(), 'Back');
        }
        destroySession();
        redirect('index.php');

    // ---- Authenticated text document reader --------------------------------
    case 'read':
        requireAuth(true);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            header('Allow: GET');
            http_response_code(405);
            exit;
        }
        $rel = $_GET['path'] ?? '';
        $real = is_string($rel) ? resolveSafePath($rel, false) : null;
        if ($real === null || !isTextDocument($real)) {
            renderMessagePage(404, 'Document not found', 'That document does not exist or is not accessible.', url(), 'Back to Root');
        }
        $contents = @file_get_contents($real);
        if ($contents === false) {
            renderMessagePage(500, 'Document unavailable', 'The document could not be read.', url(), 'Back to Root');
        }
        session_write_close();
        renderTextDocument(str_replace('\\', '/', $rel), $contents);
        exit;

    // ---- Authenticated binary endpoints ------------------------------------
    case 'stream':
    case 'download':
    case 'poster':
        requireAuth(true);
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
            header('Allow: GET, HEAD');
            http_response_code(405);
            exit;
        }
        session_write_close(); // Release the session lock so images load in parallel.

        $rel  = $_GET['path'] ?? '';
        $real = is_string($rel) ? resolveSafePath($rel, false) : null;
        if ($real === null) {
            http_response_code(404);
            exit;
        }
        $mime = detectMime($real);
        if ($mime === null) {
            http_response_code(415);
            exit;
        }
        $name    = basename(str_replace('\\', '/', $rel));
        $isVideo = str_starts_with($mime, 'video/');
        $thumb   = ($_GET['size'] ?? '') === 'thumb';
        $seed    = $real . '|' . filemtime($real) . '|' . filesize($real);

        if ($action === 'download') {
            sendFile($real, $mime, 'attachment', $name, 'download|' . $seed); // Always the untouched original.
        }

        if ($action === 'poster') {
            if (!$isVideo) {
                http_response_code(404);
                exit;
            }
            $poster = getOrCreateVideoPoster($real);
            if ($poster === null) {
                header('Content-Type: image/svg+xml');
                header('Cache-Control: private, max-age=300');
                echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 360"><rect width="640" height="360" fill="#13171d"/>'
                    . '<circle cx="320" cy="180" r="46" fill="none" stroke="#38bdf8" stroke-width="4"/>'
                    . '<path d="M306 156v48l40-24z" fill="#38bdf8"/></svg>';
                exit;
            }
            if ($thumb) {
                $poster = getOrCreateViewResizedImage($poster, 'image/jpeg', THUMB_MAX_DIMENSION);
            }
            sendFile($poster, 'image/jpeg', 'inline', pathinfo($name, PATHINFO_FILENAME) . '.jpg',
                'poster|' . ($thumb ? 'thumb|' : 'view|') . $seed);
        }

        if (isTextDocument($real)) {
            http_response_code(415);
            exit;
        }

        if ($isVideo) {
            // Preserve the actual container MIME; the download remains available for unsupported codecs.
            sendFile($real, $mime, 'inline', $name, 'video|' . $seed);
        }

        $served = $real;
        if ($thumb) {
            $served = getOrCreateViewResizedImage($real, $mime, THUMB_MAX_DIMENSION);
        } elseif (ENABLE_VIEW_RESIZE) {
            $served = getOrCreateViewResizedImage($real, $mime, VIEW_MAX_DIMENSION);
        }
        $servedMime = $served === $real ? $mime : (str_ends_with($served, '.jpg') ? 'image/jpeg' : 'image/webp');
        sendFile($served, $servedMime, 'inline', $name,
            'image|' . ($thumb ? 'thumb|' : 'view|') . ($served === $real ? 'original|' : 'resized|') . $seed);

    // ---- Explorer UI (default) ---------------------------------------------
    case 'browse':
        requireAuth(); // Renders the login view and exits when signed out.
        $browseBaseDir = DEV_MODE ? ($GLOBALS['__dev_photos_dir'] ?? '') : PHOTOS_BASE_DIR;
        if ($browseBaseDir === '' || !is_dir($browseBaseDir)) {
            renderMessagePage(500, 'Photo folder not found',
                DEV_MODE ? 'Dev mode: mock_photos directory could not be created.' : 'The photo directory "files" must exist next to the folder containing index.php.');
        }
        $relDir  = $_GET['dir'] ?? '';
        $realDir = is_string($relDir) ? resolveSafePath($relDir, true) : null;
        if ($realDir === null) {
            renderMessagePage(404, 'Folder not found', 'That folder does not exist or is not accessible.',
                url(), 'Back to Root');
        }
        $relDir = trim(str_replace('\\', '/', (string) $relDir), '/');
        session_write_close();
        renderExplorerView($relDir, scanDirectoryContents($realDir, $relDir));
        exit;

    default:
        requireAuth();
        renderMessagePage(404, 'Not found', 'Unknown action.', url(), 'Back to Root');
}

// ============================================================================
// 5. VIEWS
// ============================================================================
function icon(string $name): string
{
    $paths = [
        'home'     => '<path d="M3.5 11.5 12 4l8.5 7.5"/><path d="M5.5 10v9.5h13V10"/>',
        'up'       => '<path d="M12 19.5V5.5"/><path d="m6 11 6-6 6 6"/>',
        'grid'     => '<rect x="4" y="4" width="6.5" height="6.5" rx="1"/><rect x="13.5" y="4" width="6.5" height="6.5" rx="1"/>'
                    . '<rect x="4" y="13.5" width="6.5" height="6.5" rx="1"/><rect x="13.5" y="13.5" width="6.5" height="6.5" rx="1"/>',
        'download' => '<path d="M12 4v11"/><path d="m7 10.5 5 5 5-5"/><path d="M5 19.5h14"/>',
        'logout'   => '<path d="M14 4.5H6.5v15H14"/><path d="M10.5 12H20"/><path d="m16.5 8.5 3.5 3.5-3.5 3.5"/>',
        'sun'      => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.42 1.42m11.3 11.3 1.42 1.42M2 12h2m16 0h2M4.93 19.07l1.42-1.42m11.3-11.3 1.42-1.42"/>',
        'moon'     => '<path d="M20.1 15.4A8.5 8.5 0 0 1 8.6 3.9 8.5 8.5 0 1 0 20.1 15.4Z"/>',
        'folder'   => '<path d="M3.5 7.5a2 2 0 0 1 2-2h4l2 2.2h7a2 2 0 0 1 2 2v7.8a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2z"/>',
        'folder-up' => '<path d="M3.5 7.5a2 2 0 0 1 2-2h4l2 2.2h7a2 2 0 0 1 2 2v7.8a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2z"/><path d="M12 17v-7"/><path d="m9 13 3-3 3 3"/>',
        'info'     => '<circle cx="12" cy="12" r="8.5"/><path d="M12 11v5.5"/><path d="M12 7.6v.2"/>',
        'close'    => '<path d="m6 6 12 12M18 6 6 18"/>',
        'play'     => '<path d="M8.5 5.5v13l10.5-6.5z" fill="currentColor" stroke="none"/>',
        'pause'    => '<rect x="6.5" y="5" width="4" height="14" rx="1" fill="currentColor" stroke="none"/><rect x="13.5" y="5" width="4" height="14" rx="1" fill="currentColor" stroke="none"/>',
        'prev'     => '<path d="m14.5 5.5-6.5 6.5 6.5 6.5"/>',
        'next'     => '<path d="m9.5 5.5 6.5 6.5-6.5 6.5"/>',
        'slideshow'=> '<circle cx="12" cy="12" r="8.5"/><polygon points="10,8.5 15.5,12 10,15.5" fill="currentColor" stroke="none"/>',
        'fit'      => '<path d="M4 4h4v4H4zM16 4h4v4h-4zM4 16h4v4H4zM16 16h4v4h-4z" fill="currentColor" stroke="none"/>',
        'rotate'   => '<path d="M4 12a8 8 0 0 1 14-4.5"/><path d="M20 12a8 8 0 0 1-14 4.5"/><polyline points="4,4 4,8 8,8"/>',
        'lock'     => '<rect x="6" y="11" width="12" height="9" rx="2"/><path d="M9 11V7a3 3 0 0 1 6 0v4"/>',
    ];
    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>';
}

function renderThemeSelector(): void
{
    global $themeAddonEnabled;
    if (!$themeAddonEnabled) {
        return;
    }
    ?>
    <select class="theme-select" id="themeSelect" aria-label="Color theme">
      <option value="classic">Classic</option>
      <option value="antique">Antique</option>
      <option value="arcade">Arcade</option>
      <option value="cyberpunk">Cyberpunk</option>
      <option value="fantasy">Fantasy</option>
      <option value="frutiger-aero">Frutiger Aero</option>
      <option value="frutiger-kawaii">Frutiger Kawaii</option>
      <option value="glass">Glass</option>
      <option value="holo">Holo</option>
      <option value="neumorphic">Neumorphic</option>
      <option value="persona-5">Persona 5</option>
      <option value="steampunk">Steampunk</option>
      <option value="vaporwave">Vaporwave</option>
    </select>
    <?php
}

function renderHead(string $title): void
{
    global $themeAddonEnabled;
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="dark light">
<title><?= e($title) ?></title>
<script nonce="<?= e(CSP_NONCE) ?>">
try {
  <?php if ($themeAddonEnabled): ?>
  const palettes = ['classic', 'antique', 'arcade', 'cyberpunk', 'fantasy', 'frutiger-aero', 'frutiger-kawaii', 'glass', 'holo', 'neumorphic', 'persona-5', 'steampunk', 'vaporwave'];
  const palette = localStorage.getItem('squiddy-viewer-palette');
  document.documentElement.dataset.palette = palettes.includes(palette) ? palette : 'classic';
  <?php endif; ?>
  if (localStorage.getItem('squiddy-viewer-theme') === 'light') {
    document.documentElement.dataset.theme = 'light';
  }
} catch {}
</script>
<link rel="stylesheet" href="styles.css">
<?php if ($themeAddonEnabled): ?>
<link rel="stylesheet" href="addons/themes/themes.css">
<script defer src="addons/themes/themes.js"></script>
<?php endif; ?>
<?php
}

function renderMarkdownInline(string $text): string
{
    $tokens = [];
    $protect = static function (string $html) use (&$tokens): string {
        $token = "\x1A" . count($tokens) . "\x1A";
        $tokens[$token] = $html;
        return $token;
    };
    $format = static function (string $value): string {
        $value = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $value) ?? $value;
        $value = preg_replace('/__(.+?)__/s', '<strong>$1</strong>', $value) ?? $value;
        $value = preg_replace('/~~(?=\S)(.+?\S)~~/s', '<del>$1</del>', $value) ?? $value;
        $value = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/s', '<em>$1</em>', $value) ?? $value;
        return preg_replace('/(?<!_)_([^_]+)_(?!_)/s', '<em>$1</em>', $value) ?? $value;
    };

    $text = preg_replace_callback('/(`+)(.+?)\1/s',
        static fn (array $match): string => $protect('<code>' . e($match[2]) . '</code>'), $text) ?? $text;
    $text = e($text);
    $text = preg_replace_callback(
        '~\[([^\]]+)\]\((https?://[^\s)]+|mailto:[^\s)]+|/(?!/)[^\s)]*|\.\.?/[^\s)]*|#[^\s)]*|\?[^\s)]*)\)~i',
        static function (array $match) use ($protect, $format): string {
            $external = preg_match('~^https?://~i', $match[2]) === 1;
            $target = $external ? ' target="_blank" rel="noopener noreferrer"' : '';
            return $protect('<a href="' . $match[2] . '"' . $target . '>' . $format($match[1]) . '</a>');
        },
        $text
    ) ?? $text;
    $text = preg_replace_callback('~(?<![A-Za-z0-9_/"=])((?:https?://|www\.)[^\s<]+)~i',
        static function (array $match) use ($protect): string {
            $url = rtrim($match[1], '.,!?;:');
            while (str_ends_with($url, ')') && substr_count($url, '(') < substr_count($url, ')')) {
                $url = substr($url, 0, -1);
            }
            if ($url === '') {
                return $match[1];
            }
            $href = preg_match('~^www\.~i', $url) === 1 ? 'https://' . $url : $url;
            $link = $protect('<a href="' . $href . '" target="_blank" rel="noopener noreferrer">' . $url . '</a>');
            return $link . substr($match[1], strlen($url));
        },
        $text
    ) ?? $text;
    $text = preg_replace_callback('~(?<![A-Za-z0-9._%+-])([A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,})~',
        static fn (array $match): string => $protect('<a href="mailto:' . $match[1] . '">' . $match[1] . '</a>'), $text) ?? $text;
    $text = $format($text);
    return strtr($text, $tokens);
}

function markdownTableCells(string $line): array
{
    $cells = [];
    $cell = '';
    $codeTicks = 0;
    $length = strlen($line);
    $leadingPipe = isset($line[0]) && $line[0] === '|';
    $trailingPipe = false;

    for ($i = 0; $i < $length; $i++) {
        $character = $line[$i];
        if ($character === '\\' && ($line[$i + 1] ?? '') === '|') {
            $cell .= '|';
            $i++;
            $trailingPipe = false;
            continue;
        }
        if ($character === '`') {
            $run = 1;
            while (($line[$i + $run] ?? '') === '`') {
                $run++;
            }
            if ($codeTicks === 0) {
                $codeTicks = $run;
            } elseif ($codeTicks === $run) {
                $codeTicks = 0;
            }
            $cell .= str_repeat('`', $run);
            $i += $run - 1;
            $trailingPipe = false;
            continue;
        }
        if ($character === '|' && $codeTicks === 0) {
            $cells[] = trim($cell);
            $cell = '';
            $trailingPipe = $i === $length - 1;
            continue;
        }
        $cell .= $character;
        if (trim($character) !== '') {
            $trailingPipe = false;
        }
    }
    $cells[] = trim($cell);
    if ($leadingPipe) {
        array_shift($cells);
    }
    if ($trailingPipe) {
        array_pop($cells);
    }
    return $cells;
}

function renderMarkdown(string $source): string
{
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $source));
    $html = '';
    $paragraph = [];
    $listType = null;
    $inCode = false;
    $code = [];
    $flushParagraph = static function () use (&$paragraph, &$html): void {
        if ($paragraph !== []) {
            $html .= '<p>' . implode(' ', array_map('renderMarkdownInline', $paragraph)) . '</p>';
            $paragraph = [];
        }
    };
    $closeList = static function () use (&$listType, &$html): void {
        if ($listType !== null) {
            $html .= '</' . $listType . '>';
            $listType = null;
        }
    };

    for ($lineNumber = 0; $lineNumber < count($lines); $lineNumber++) {
        $line = $lines[$lineNumber];
        if (!$inCode && isset($lines[$lineNumber + 1])) {
            $headers = markdownTableCells($line);
            $separators = markdownTableCells($lines[$lineNumber + 1]);
            if (count($headers) > 0 && count($headers) === count($separators)
                && array_reduce($separators, static fn (bool $valid, string $cell): bool => $valid
                    && preg_match('/^:?-+:?$/', $cell) === 1, true)) {
                $flushParagraph();
                $closeList();
                $alignments = array_map(static function (string $cell): string {
                    $left = str_starts_with($cell, ':');
                    $right = str_ends_with($cell, ':');
                    return $left && $right ? 'center' : ($right ? 'right' : ($left ? 'left' : ''));
                }, $separators);
                $html .= '<div class="markdown-table-wrap"><table class="markdown-table"><thead><tr>';
                foreach ($headers as $index => $header) {
                    $alignment = $alignments[$index] !== '' ? ' class="markdown-align-' . $alignments[$index] . '"' : '';
                    $html .= '<th scope="col"' . $alignment . '>' . renderMarkdownInline($header) . '</th>';
                }
                $html .= '</tr></thead><tbody>';
                $lineNumber++;
                while (isset($lines[$lineNumber + 1]) && trim($lines[$lineNumber + 1]) !== ''
                    && str_contains($lines[$lineNumber + 1], '|')) {
                    $row = array_slice(array_pad(markdownTableCells($lines[$lineNumber + 1]), count($headers), ''), 0, count($headers));
                    $html .= '<tr>';
                    foreach ($row as $index => $value) {
                        $alignment = $alignments[$index] !== '' ? ' class="markdown-align-' . $alignments[$index] . '"' : '';
                        $html .= '<td' . $alignment . '>' . renderMarkdownInline($value) . '</td>';
                    }
                    $html .= '</tr>';
                    $lineNumber++;
                }
                $html .= '</tbody></table></div>';
                continue;
            }
        }
        if (preg_match('/^\s*```/', $line)) {
            $flushParagraph();
            $closeList();
            if ($inCode) {
                $html .= '<pre><code>' . e(implode("\n", $code)) . '</code></pre>';
                $code = [];
                $inCode = false;
            } else {
                $inCode = true;
            }
            continue;
        }
        if ($inCode) {
            $code[] = $line;
            continue;
        }
        if (trim($line) === '') {
            $flushParagraph();
            $closeList();
            continue;
        }
        if (preg_match('/^\s{0,3}(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $match)) {
            $flushParagraph();
            $closeList();
            $level = strlen($match[1]);
            $html .= '<h' . $level . '>' . renderMarkdownInline($match[2]) . '</h' . $level . '>';
            continue;
        }
        if (preg_match('/^\s{0,3}(?:-{3,}|_{3,}|\*{3,})\s*$/', $line)) {
            $flushParagraph();
            $closeList();
            $html .= '<hr>';
            continue;
        }
        if (preg_match('/^\s{0,3}>\s?(.*)$/', $line, $match)) {
            $flushParagraph();
            $closeList();
            $html .= '<blockquote><p>' . renderMarkdownInline($match[1]) . '</p></blockquote>';
            continue;
        }
        if (preg_match('/^\s*[-+*]\s+(.+)$/', $line, $match)) {
            $flushParagraph();
            if ($listType !== 'ul') {
                $closeList();
                $html .= '<ul>';
                $listType = 'ul';
            }
            if (preg_match('/^\[([ xX])\]\s+(.+)$/', $match[1], $task) === 1) {
                $checked = strtolower($task[1]) === 'x';
                $html .= '<li class="task-list-item"><input type="checkbox" disabled'
                    . ($checked ? ' checked' : '') . ' aria-label="' . ($checked ? 'Completed task' : 'Incomplete task') . '"> '
                    . renderMarkdownInline($task[2]) . '</li>';
            } else {
                $html .= '<li>' . renderMarkdownInline($match[1]) . '</li>';
            }
            continue;
        }
        if (preg_match('/^\s*\d+[.)]\s+(.+)$/', $line, $match)) {
            $flushParagraph();
            if ($listType !== 'ol') {
                $closeList();
                $html .= '<ol>';
                $listType = 'ol';
            }
            $html .= '<li>' . renderMarkdownInline($match[1]) . '</li>';
            continue;
        }
        $closeList();
        $paragraph[] = trim($line);
    }
    $flushParagraph();
    $closeList();
    if ($inCode) {
        $html .= '<pre><code>' . e(implode("\n", $code)) . '</code></pre>';
    }
    return $html;
}

function renderTextDocument(string $relativePath, string $contents): void
{
    $name = basename($relativePath);
    $parent = str_contains($relativePath, '/') ? substr($relativePath, 0, strrpos($relativePath, '/')) : '';
    $backUrl = $parent === '' ? url() : url(['dir' => $parent]);
    $isMarkdown = isMarkdownDocument($name);
    renderHead($name . ' — Photo Archive');
    ?>
</head>
<body class="document-page">
<header class="topbar">
  <nav class="tb-left" aria-label="Document navigation">
    <a class="icon-btn" href="<?= e($backUrl) ?>" title="Back to folder" aria-label="Back to folder"><?= icon('up') ?></a>
    <div class="crumbs"><a href="<?= e(url()) ?>">Root</a><span class="sep">/</span><span title="<?= e($name) ?>"><?= e($name) ?></span></div>
  </nav>
  <div class="tb-center">
    <span class="f-name"><?= e($name) ?></span>
    <span class="f-meta"><?= $isMarkdown ? 'Markdown document' : 'Plain text document' ?></span>
  </div>
  <div class="tb-right">
    <a class="dl-btn" href="<?= e(url(['action' => 'download', 'path' => $relativePath])) ?>" title="Download original" aria-label="Download original"><?= icon('download') ?><span class="label">Download</span></a>
    <?php renderThemeSelector(); ?>
    <button class="icon-btn theme-toggle" id="themeToggle" type="button" title="Switch to light mode" aria-label="Switch to light mode" aria-pressed="false">
      <span class="theme-icon-sun" aria-hidden="true"><?= icon('sun') ?></span><span class="theme-icon-moon" aria-hidden="true"><?= icon('moon') ?></span>
    </button>
    <form class="logout-form" method="post" action="<?= e(url(['action' => 'logout'])) ?>">
      <input type="hidden" name="csrf_token" value="<?= e((string) ($_SESSION['csrf_token'] ?? '')) ?>">
      <button class="icon-btn" type="submit" title="Log out" aria-label="Log out"><?= icon('logout') ?></button>
    </form>
  </div>
</header>
<main class="document-reader">
  <?php if ($isMarkdown): ?>
  <article class="markdown-document"><?= renderMarkdown($contents) ?></article>
  <?php else: ?>
  <pre class="text-document"><?= e($contents) ?></pre>
  <?php endif; ?>
</main>
<script nonce="<?= e(CSP_NONCE) ?>">
(() => {
  const toggle = document.querySelector('#themeToggle');
  if (!toggle) return;
  const key = 'squiddy-viewer-theme';
  const setTheme = (theme, persist = false) => {
    const light = theme === 'light';
    document.documentElement.dataset.theme = light ? 'light' : 'dark';
    const label = 'Switch to ' + (light ? 'dark' : 'light') + ' mode';
    toggle.setAttribute('aria-label', label);
    toggle.title = label;
    toggle.setAttribute('aria-pressed', String(light));
    if (persist) {
      try { localStorage.setItem(key, light ? 'light' : 'dark'); } catch {}
    }
  };
  setTheme(document.documentElement.dataset.theme || 'dark');
  toggle.addEventListener('click', () => setTheme(document.documentElement.dataset.theme === 'light' ? 'dark' : 'light', true));
})();
</script>
</body>
</html>
<?php
}

function renderMessagePage(int $status, string $title, string $message, string $linkHref = '', string $linkLabel = ''): never
{
    http_response_code($status);
    renderHead($title);
    ?>
</head>
<body>
<main class="center-page">
  <div class="card" role="alert">
    <span class="code"><?= $status ?></span>
    <h1><?= e($title) ?></h1>
    <p><?= e($message) ?></p>
    <?php if ($linkHref !== ''): ?><a class="btn subtle" href="<?= e($linkHref) ?>"><?= e($linkLabel) ?></a><?php endif; ?>
  </div>
</main>
</body>
</html>
<?php
    exit;
}

function renderLoginView(): void
{
    renderHead('Sign in — Photo Archive');
    ?>
</head>
<body>
<main class="center-page">
  <div class="card">
    <h1>Photo Archive</h1>
    <p>This is a private archive. Sign in with the authorized Google account to continue.</p>
    <a class="btn" href="<?= e(url(['action' => 'login'])) ?>">
      <svg width="18" height="18" viewBox="0 0 48 48" aria-hidden="true">
        <path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.5 5.4 2.6 13.2l7.9 6.2C12.4 13.6 17.7 9.5 24 9.5z"/>
        <path fill="#4285F4" d="M46.5 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.7c-.6 3-2.3 5.500-4.800 7.200l7.700 6c4.500-4.200 6.900-10.300 6.900-17.700z"/>
        <path fill="#FBBC05" d="M10.500 28.600c-.5-1.500-.8-3-.8-4.600s.3-3.100.8-4.600l-7.900-6.200C.9 16.500 0 20.100 0 24s.9 7.500 2.600 10.800l7.900-6.200z"/>
        <path fill="#34A853" d="M24 48c6.500 0 11.900-2.100 15.900-5.800l-7.700-6c-2.200 1.500-5 2.300-8.200 2.300-6.300 0-11.600-4.100-13.500-9.900l-7.900 6.200C6.500 42.600 14.600 48 24 48z"/>
      </svg>
      Sign in with Google
    </a>
    <?php if (!isConfigured()): ?>
    <p class="note">Setup required: fill in the CONFIGURATION block at the top of index.php.</p>
    <?php endif; ?>
  </div>
</main>
</body>
</html>
<?php
}

/** @param array<string, array> $contents */
function renderExplorerView(string $relDir, array $contents): void
{
    $folders    = $contents['folders'];
    $images     = $contents['images'];
    $documents  = $contents['documents'];
    $total      = count($images);
    $entryTotal = $total + count($documents);
    $segments = $relDir === '' ? [] : explode('/', $relDir);
    $current  = $segments ? $segments[count($segments) - 1] : 'Root';
    $atRoot   = $relDir === '';
    $parent   = implode('/', array_slice($segments, 0, -1));
    $parentUrl = $atRoot ? '' : url($parent === '' ? [] : ['dir' => $parent]);

    $hasVideo   = (bool) array_filter($images, static fn (array $i): bool => $i['kind'] === 'video');
    $posterMode = $hasVideo && ffmpegBinary() !== null ? 'server' : 'client';

    $crumbs = [];
    $acc = '';
    foreach ($segments as $i => $segment) {
        $acc = $acc === '' ? $segment : $acc . '/' . $segment;
        $crumbs[] = ['name' => $segment, 'url' => url(['dir' => $acc]), 'last' => $i === count($segments) - 1];
    }

    renderHead($current . ' — Photo Archive');
    ?>
</head>
<body class="<?= $folders ? '' : 'no-folders ' ?>folder-view-active" data-parent-url="<?= e($parentUrl) ?>">

<header class="topbar">
  <nav class="tb-left" aria-label="Folder navigation">
    <a class="icon-btn" href="<?= e(url()) ?>" title="Root folder" aria-label="Root folder"><?= icon('home') ?></a>
    <a class="icon-btn<?= $atRoot ? ' is-disabled' : '' ?>" <?= $atRoot ? 'aria-disabled="true" tabindex="-1"' : 'href="' . e($parentUrl) . '"' ?>
       title="Parent folder (Backspace)" aria-label="Parent folder"><?= icon('up') ?></a>
    <div class="crumbs">
      <a href="<?= e(url()) ?>"<?= $atRoot ? ' aria-current="page"' : '' ?>>Root</a>
      <?php if (count($crumbs) > 1): ?><span class="sep ellipsis">/ …</span><?php endif; ?>
      <?php foreach ($crumbs as $crumb): ?>
        <?php if ($crumb['last']): ?>
          <span class="sep">/</span><a href="<?= e($crumb['url']) ?>" aria-current="page" title="<?= e($crumb['name']) ?>"><?= e($crumb['name']) ?></a>
        <?php else: ?>
          <span class="sep mid-sep">/</span><a class="mid" href="<?= e($crumb['url']) ?>" title="<?= e($crumb['name']) ?>"><?= e($crumb['name']) ?></a>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
  </nav>

  <div class="tb-center">
    <?php if ($entryTotal > 0): ?>
      <div class="folder-context">
        <span class="f-name"><?= e($current) ?></span>
        <span class="f-meta"><?= count($folders) ?> folder<?= count($folders) === 1 ? '' : 's' ?> · <?= $entryTotal ?> item<?= $entryTotal === 1 ? '' : 's' ?></span>
      </div>
      <?php if ($total > 0): ?>
      <div class="slide-context">
        <span class="f-name" id="fName" title="<?= e($images[0]['name']) ?>"><?= e($images[0]['name']) ?></span>
        <span class="f-meta">
          <span class="counter" id="fCounter">1 / <?= $total ?></span>
          <span class="details" id="fDetails"></span>
          <span class="date" id="fDate"></span>
          <button class="icon-btn info-btn" id="infoBtn" type="button" aria-label="Photo details" aria-expanded="false" aria-controls="infoPop"><?= icon('info') ?></button>
        </span>
      </div>
      <?php endif; ?>
    <?php else: ?>
      <span class="f-name"><?= e($current) ?></span>
      <span class="f-meta">No photos or documents in this folder</span>
    <?php endif; ?>
  </div>

  <div class="tb-right">
    <?php if ($total > 0): ?>
      <button class="icon-btn" id="viewModeBtn" type="button" title="Switch to slider view" aria-label="Switch to slider view" aria-pressed="true">
        <span class="mode-icon-folder"><?= icon('folder') ?></span><span class="mode-icon-slider"><?= icon('slideshow') ?></span>
      </button>
      <button class="icon-btn" id="gridBtn" type="button" title="Thumbnail drawer (G)" aria-label="Thumbnail drawer" aria-expanded="false" aria-controls="drawer"><?= icon('grid') ?></button>
      <a class="dl-btn" id="dlBtn" href="<?= e(url(['action' => 'download', 'path' => $images[0]['rel']])) ?>" title="Download original (D)" aria-label="Download original"><?= icon('download') ?><span class="label">Download</span></a>
    <?php endif; ?>
    <?php renderThemeSelector(); ?>
    <button class="icon-btn theme-toggle" id="themeToggle" type="button" title="Switch to light mode" aria-label="Switch to light mode" aria-pressed="false">
      <span class="theme-icon-sun" aria-hidden="true"><?= icon('sun') ?></span><span class="theme-icon-moon" aria-hidden="true"><?= icon('moon') ?></span>
    </button>
    <form class="logout-form" method="post" action="<?= e(url(['action' => 'logout'])) ?>">
      <input type="hidden" name="csrf_token" value="<?= e((string) $_SESSION['csrf_token']) ?>">
      <?php if (str_starts_with((string) ($_SESSION['user_avatar'] ?? ''), 'https://lh3.googleusercontent.com/')): ?>
        <img class="avatar" src="<?= e((string) $_SESSION['user_avatar']) ?>" alt="" referrerpolicy="no-referrer" title="<?= e((string) ($_SESSION['user_email'] ?? '')) ?>">
      <?php endif; ?>
      <button class="icon-btn" type="submit" title="Log out" aria-label="Log out"><?= icon('logout') ?></button>
    </form>
  </div>

  <?php if ($total > 0): ?>
  <div class="info-pop" id="infoPop" hidden>
    <dl>
      <dt>Dimensions</dt><dd id="pDims"></dd>
      <dt>Size</dt><dd id="pSize"></dd>
      <dt>Modified</dt><dd id="pDate"></dd>
    </dl>
  </div>
  <?php endif; ?>
</header>

<nav class="folderbar" aria-label="Subfolders">
  <?php foreach ($folders as $folder): ?>
    <a class="chip" href="<?= e(url(['dir' => $folder['rel']])) ?>"><?= icon('folder') ?><span><?= e($folder['name']) ?></span><span class="count">(<?= $folder['count'] ?>)</span></a>
  <?php endforeach; ?>
</nav>

<main class="folder-view" id="folderView" aria-label="Folder contents">
  <div class="folder-view-heading">
    <h1><?= e($current) ?></h1>
     <p><?= count($folders) ?> folder<?= count($folders) === 1 ? '' : 's' ?> · <?= $entryTotal ?> item<?= $entryTotal === 1 ? '' : 's' ?></p>
  </div>
  <div class="folder-grid" id="folderGrid">
<?php if (!$atRoot): ?>
    <a class="folder-card" href="<?= e($parentUrl) ?>" aria-label="Parent folder"><?= icon('folder-up') ?><span class="nm">Parent folder</span></a>
<?php endif; ?>
<?php foreach ($folders as $folder): ?>
    <a class="folder-card" href="<?= e(url(['dir' => $folder['rel']])) ?>"><?= icon('folder') ?><span class="nm"><?= e($folder['name']) ?></span><span class="count"><?= $folder['count'] ?> item<?= $folder['count'] === 1 ? '' : 's' ?></span></a>
<?php endforeach; ?>
<?php foreach ($images as $i => $img):
    $isVideo = $img['kind'] === 'video';
    $src = url(['action' => $isVideo ? 'poster' : 'stream', 'path' => $img['rel'], 'size' => 'thumb']); ?>
    <button class="folder-item" type="button" data-index="<?= $i ?>" aria-label="Open in slider: <?= e($img['name']) ?>">
      <img src="<?= e($src) ?>" alt="" loading="lazy" decoding="async">
      <?php if ($isVideo): ?><span class="folder-play"><?= icon('play') ?></span><?php endif; ?>
      <span class="folder-item-name"><?= e($img['name']) ?></span>
    </button>
<?php endforeach; ?>
<?php foreach ($documents as $document):
    $extension = strtolower(pathinfo($document['name'], PATHINFO_EXTENSION));
    $badge = strtoupper($extension); ?>
    <a class="folder-item document-item" href="<?= e(url(['action' => 'read', 'path' => $document['rel']])) ?>" aria-label="Read <?= e($document['name']) ?>">
      <span class="document-icon" aria-hidden="true"><span><?= e($badge) ?></span></span>
      <span class="folder-item-name"><?= e($document['name']) ?></span>
    </a>
<?php endforeach; ?>
<?php if (!$folders && !$images && !$documents): ?>
    <div class="empty">
      <h2>No photos, documents or folders here</h2>
      <p>This folder is empty.</p>
      <?php if (!$atRoot): ?><a class="btn" href="<?= e($parentUrl) ?>">Back to Parent Folder</a><?php endif; ?>
    </div>
<?php endif; ?>
  </div>
</main>

<main class="viewer-stage" id="viewerStage">
  <div class="stage-loader" id="stageLoader" aria-hidden="true"></div>
<?php if ($total > 0): ?>
  <flex-slider id="photoSlider" tabindex="0" aria-label="Folder Image Viewer" label="Folder Image Viewer" height="100%" nav theme="dark" loop="off" duration="320" keyboard="off">
<?php foreach ($images as $i => $img):
    $isVideo = $img['kind'] === 'video';
    $src     = url(['action' => $isVideo ? 'poster' : 'stream', 'path' => $img['rel']]); ?>
    <img src="<?= e($src) ?>" alt="<?= e($img['name']) ?>" loading="lazy" decoding="async"
         data-index="<?= $i ?>"
         data-kind="<?= $img['kind'] ?>"
         data-filename="<?= e($img['name']) ?>"
         data-dimensions="<?= $isVideo ? 'Video' : ($img['width'] > 0 ? $img['width'] . ' × ' . $img['height'] : '—') ?>"
         data-filesize="<?= e(formatBytes($img['size'])) ?>"
         data-modified="<?= e(date('Y-m-d H:i', $img['mtime'])) ?>"
         data-thumb-url="<?= e($src . '&size=thumb') ?>"
<?php if ($isVideo): ?>
         data-video-url="<?= e(url(['action' => 'stream', 'path' => $img['rel']])) ?>"
         data-poster="<?= $posterMode ?>"
<?php endif; ?>
         data-download-url="<?= e(url(['action' => 'download', 'path' => $img['rel']])) ?>">
<?php endforeach; ?>
  </flex-slider>
  <button class="fb-arrow prev" id="fbPrev" type="button" aria-label="Previous photo"><?= icon('prev') ?></button>
  <button class="fb-arrow next" id="fbNext" type="button" aria-label="Next photo"><?= icon('next') ?></button>
  <button class="play-badge" id="playBadge" type="button" aria-label="Play video" hidden><?= icon('play') ?></button>
  <div class="viewer-controls" id="viewerControls">
    <div class="vc-group">
      <span class="vc-label">Fit</span>
      <button class="vc-btn active" id="fitContain" type="button" title="Contain (C)" aria-label="Contain fit" aria-pressed="true">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><rect x="6" y="8" width="12" height="8" rx="1" fill="currentColor" stroke="none"/></svg>
      </button>
      <button class="vc-btn" id="fitCover" type="button" title="Cover (V)" aria-label="Cover fit" aria-pressed="false">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><rect x="3" y="5" width="18" height="14" rx="2" fill="currentColor" stroke="none" opacity="0.4"/></svg>
      </button>
      <button class="vc-btn" id="fitFill" type="button" title="Fill (F)" aria-label="Fill fit" aria-pressed="false">
        <svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 12h10M12 7v10" stroke-width="1.2"/></svg>
      </button>
    </div>
    <div class="vc-sep"></div>
    <div class="vc-group" id="slideshowGroup">
      <span class="vc-label">Slideshow</span>
      <button class="vc-btn slideshow-btn" id="slideshowBtn" type="button" title="Toggle slideshow (S)" aria-label="Toggle slideshow" aria-pressed="false"><?= icon('slideshow') ?></button>
      <input class="vc-speed" id="slideshowSpeed" type="number" min="1" max="30" value="3" step="0.5" aria-label="Slideshow speed seconds" title="Seconds per slide">
    </div>
    <div class="vc-sep"></div>
    <div class="vc-group">
      <button class="vc-btn" id="rotateBtn" type="button" title="Rotate (R)" aria-label="Rotate"><?= icon('rotate') ?></button>
      <button class="vc-btn" id="lockBtn" type="button" title="Lock orientation (L)" aria-label="Lock orientation" aria-pressed="false"><?= icon('lock') ?></button>
    </div>
  </div>
<?php endif; ?>
</main>

<?php if ($total > 0): ?>
<aside class="drawer" id="drawer" aria-label="Thumbnails" aria-hidden="true" inert>
  <div class="drawer-toolbar">
    <div class="drawer-search-wrap">
      <input class="drawer-search" id="drawerSearch" type="search" placeholder="Search files…" autocomplete="off" aria-label="Search thumbnails">
    </div>
    <div class="drawer-controls">
      <div class="ctrl-group">
        <span class="ctrl-label">Sort</span>
        <select id="drawerSort" aria-label="Sort by">
          <option value="name">Name</option>
          <option value="date">Date</option>
          <option value="size">Size</option>
          <option value="type">Type</option>
        </select>
      </div>
      <div class="ctrl-group">
        <span class="ctrl-label">Type</span>
        <button class="chip-btn active" data-filter="all" type="button">All</button>
        <button class="chip-btn" data-filter="image" type="button">Images</button>
        <button class="chip-btn" data-filter="video" type="button">Videos</button>
      </div>
      <div class="ctrl-group">
        <span class="ctrl-label">Size</span>
        <button class="size-btn" data-size="sm" type="button" title="Small" aria-label="Small thumbnails">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
        </button>
        <button class="size-btn active" data-size="md" type="button" title="Medium" aria-label="Medium thumbnails">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="8" height="8" rx="1"/><rect x="13" y="3" width="8" height="8" rx="1"/><rect x="8" y="13" width="8" height="8" rx="1"/></svg>
        </button>
        <button class="size-btn" data-size="lg" type="button" title="Large" aria-label="Large thumbnails">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="4" y="4" width="16" height="16" rx="1"/></svg>
        </button>
      </div>
      <span class="drawer-count" id="drawerCount"></span>
    </div>
  </div>
  <div class="drawer-grid">
    <div class="thumbs">
<?php foreach ($images as $i => $img): ?>
    <button class="thumb" type="button" data-index="<?= $i ?>" data-kind="<?= $img['kind'] ?>" data-name="<?= e($img['name']) ?>" data-date="<?= $img['mtime'] ?>" data-size="<?= $img['size'] ?>" title="<?= e($img['name']) ?>" aria-label="<?= e($img['name']) ?>">
      <img alt="" loading="lazy" decoding="async">
      <span class="thumb-name"><?= e($img['name']) ?></span>
      <?= $img['kind'] === 'video' ? icon('play') : '' ?>
    </button>
<?php endforeach; ?>
    </div>
    <div class="drawer-empty" id="drawerEmpty">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
      <span>No matching files</span>
    </div>
  </div>
</aside>

<?php endif; ?>
<script nonce="<?= e(CSP_NONCE) ?>">
(() => {
  'use strict';
  const $ = (sel, root = document) => root.querySelector(sel);
  const themeToggle = $('#themeToggle');
  const themePreferenceKey = 'squiddy-viewer-theme';
  const setTheme = (theme, persist = false) => {
    const selectedTheme = theme === 'light' ? 'light' : 'dark';
    document.documentElement.dataset.theme = selectedTheme;
    if (themeToggle) {
      const label = 'Switch to ' + (selectedTheme === 'light' ? 'dark' : 'light') + ' mode';
      themeToggle.setAttribute('aria-label', label);
      themeToggle.title = label;
      themeToggle.setAttribute('aria-pressed', String(selectedTheme === 'light'));
    }
    if (persist) {
      try { localStorage.setItem(themePreferenceKey, selectedTheme); } catch {}
    }
  };
  if (themeToggle) {
    setTheme(document.documentElement.dataset.theme || 'dark');
    themeToggle.addEventListener('click', () => {
      setTheme(document.documentElement.dataset.theme === 'light' ? 'dark' : 'light', true);
    });
  }
  const parentUrl = document.body.dataset.parentUrl || '';
  const slider = $('#photoSlider');
  const playerOpen = () => !!$('quicktime-modal');
  const typingIn = (t) => t instanceof HTMLElement && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));

  // Folder-level shortcuts work even in folders without photos.
  document.addEventListener('keydown', (ev) => {
    if (playerOpen() || typingIn(ev.target) || ev.ctrlKey || ev.metaKey) return;
    if ((ev.key === 'Backspace' && !ev.altKey) || (ev.altKey && ev.key === 'ArrowUp')) {
      if (parentUrl) { ev.preventDefault(); location.href = parentUrl; }
    }
  });
  if (!slider) return;

  /* ------------------------------------------------------------ elements */
  const items = Array.from(slider.querySelectorAll('img'));
  const ui = {
    name: $('#fName'), counter: $('#fCounter'), details: $('#fDetails'), date: $('#fDate'), viewBtn: $('#viewModeBtn'),
    download: $('#dlBtn'), gridBtn: $('#gridBtn'), drawer: $('#drawer'), infoBtn: $('#infoBtn'), infoPop: $('#infoPop'),
    pDims: $('#pDims'), pSize: $('#pSize'), pDate: $('#pDate'), playBadge: $('#playBadge'),
    stageLoader: $('#stageLoader'),
  };
  const thumbs = Array.from(ui.drawer.querySelectorAll('.thumb'));
  const clamp = (n) => Math.min(Math.max(n, 0), items.length - 1);

  /* ------------------------------------------- drawer toolbar controls */
  const drawerSearch = $('#drawerSearch');
  const drawerSort = $('#drawerSort');
  const drawerCount = $('#drawerCount');
  const drawerEmpty = $('#drawerEmpty');
  const filterBtns = ui.drawer.querySelectorAll('.chip-btn[data-filter]');
  const sizeBtns = ui.drawer.querySelectorAll('.size-btn[data-size]');
  const thumbsGrid = ui.drawer.querySelector('.thumbs');

  let currentFilter = 'all';
  let currentSort = 'name';
  let currentSize = 'md';

  function updateDrawerCount() {
    const visible = thumbs.filter(t => !t.classList.contains('hidden')).length;
    drawerCount.textContent = visible + ' / ' + thumbs.length + ' items';
    drawerEmpty.classList.toggle('visible', visible === 0);
  }

  function applyFilterAndSort() {
    const query = (drawerSearch.value || '').toLowerCase().trim();

    // Build sorted index array
    let indices = thumbs.map((t, i) => i);

    // Filter by type
    if (currentFilter !== 'all') {
      indices = indices.filter(i => thumbs[i].dataset.kind === currentFilter);
    }

    // Filter by search query
    if (query) {
      indices = indices.filter(i => thumbs[i].dataset.name.toLowerCase().includes(query));
    }

    // Sort
    indices.sort((a, b) => {
      const ta = thumbs[a], tb = thumbs[b];
      switch (currentSort) {
        case 'name': return (ta.dataset.name || '').localeCompare(tb.dataset.name || '');
        case 'date': return (parseInt(ta.dataset.date) || 0) - (parseInt(tb.dataset.date) || 0);
        case 'size': return (parseInt(ta.dataset.size) || 0) - (parseInt(tb.dataset.size) || 0);
        case 'type': return (ta.dataset.kind || '').localeCompare(tb.dataset.kind || '');
        default: return 0;
      }
    });

    // Reorder DOM
    const fragment = document.createDocumentFragment();
    indices.forEach(i => fragment.appendChild(thumbs[i]));
    thumbsGrid.appendChild(fragment);

    // Show/hide based on filter+search (already handled by reorder, but hide non-matching)
    const visibleSet = new Set(indices);
    thumbs.forEach((t, i) => {
      t.classList.toggle('hidden', !visibleSet.has(i));
    });

    updateDrawerCount();
  }

  // Search input
  let searchTimer;
  drawerSearch.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(applyFilterAndSort, 150);
  });

  // Sort select
  drawerSort.addEventListener('change', () => {
    currentSort = drawerSort.value;
    applyFilterAndSort();
  });

  // Filter buttons
  filterBtns.forEach(btn => {
    btn.addEventListener('click', () => {
      filterBtns.forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      currentFilter = btn.dataset.filter;
      applyFilterAndSort();
    });
  });

  // Size buttons
  sizeBtns.forEach(btn => {
    btn.addEventListener('click', () => {
      sizeBtns.forEach(b => b.classList.remove('active'));
      btn.classList.add('active');
      currentSize = btn.dataset.size;
      thumbsGrid.classList.remove('size-sm', 'size-lg');
      if (currentSize !== 'md') thumbsGrid.classList.add('size-' + currentSize);
    });
  });

  // Initial count
  updateDrawerCount();

  /* ------------------------------------------- viewer controls */
  const viewerControls = $('#viewerControls');
  const fitContainBtn = $('#fitContain');
  const fitCoverBtn = $('#fitCover');
  const fitFillBtn = $('#fitFill');
  const slideshowBtn = $('#slideshowBtn');
  const slideshowSpeed = $('#slideshowSpeed');
  const slideshowGroup = $('#slideshowGroup');
  const rotateBtn = $('#rotateBtn');
  const lockBtn = $('#lockBtn');

  let currentFit = 'contain';
  let slideshowTimer = null;
  let slideshowRunning = false;
  let rotation = 0;
  let rotationLocked = false;

  function setFitMode(mode) {
    currentFit = mode;
    const fitBtns = [fitContainBtn, fitCoverBtn, fitFillBtn];
    fitBtns.forEach(b => b.classList.remove('active'));
    ({ contain: fitContainBtn, cover: fitCoverBtn, fill: fitFillBtn })[mode].classList.add('active');
    [fitContainBtn, fitCoverBtn, fitFillBtn].forEach(b => b.setAttribute('aria-pressed', b.classList.contains('active')));
    slider.setAttribute('fit-mode', mode);
    const imgs = slider.querySelectorAll('img');
    imgs.forEach(img => img.style.objectFit = mode);
  }

  fitContainBtn.addEventListener('click', () => setFitMode('contain'));
  fitCoverBtn.addEventListener('click', () => setFitMode('cover'));
  fitFillBtn.addEventListener('click', () => setFitMode('fill'));

  function toggleSlideshow() {
    slideshowRunning = !slideshowRunning;
    slideshowBtn.setAttribute('aria-pressed', String(slideshowRunning));
    slideshowGroup.classList.toggle('slideshow-active', slideshowRunning);
    slideshowSpeed.disabled = !slideshowRunning;

    if (slideshowRunning) {
      const speed = parseFloat(slideshowSpeed.value) || 3;
      slideshowTimer = setInterval(() => {
        goTo(index + 1);
      }, speed * 1000);
    } else {
      clearInterval(slideshowTimer);
      slideshowTimer = null;
    }
  }

  slideshowBtn.addEventListener('click', toggleSlideshow);
  slideshowSpeed.addEventListener('change', () => {
    if (slideshowRunning) {
      clearInterval(slideshowTimer);
      const speed = parseFloat(slideshowSpeed.value) || 3;
      slideshowTimer = setInterval(() => goTo(index + 1), speed * 1000);
    }
  });

  function rotateImage(deg) {
    if (rotationLocked) return;
    rotation = (rotation + deg + 360) % 360;
    const activeImg = items[index];
    if (activeImg) {
      activeImg.style.transform = 'rotate(' + rotation + 'deg)';
    }
  }

  rotateBtn.addEventListener('click', () => rotateImage(90));
  lockBtn.addEventListener('click', () => {
    rotationLocked = !rotationLocked;
    lockBtn.setAttribute('aria-pressed', String(rotationLocked));
    lockBtn.classList.toggle('active', rotationLocked);
    if (!rotationLocked) {
      rotation = 0;
      const activeImg = items[index];
      if (activeImg) activeImg.style.transform = '';
    }
  });

  let index = -1;
  let mode = null;            // 'fallback' (scroll-snap) once initialized
  let fallbackObserver = null;
  const warmed = new Set();

  /* -------------------------------------------- active slide -> topbar sync */
  function warm(i) {
    const img = items[i];
    if (!img || warmed.has(i)) return;
    warmed.add(i);
    if (img.getAttribute('src')) new Image().src = img.getAttribute('src'); // Neighbours are in cache before you swipe.
  }

  /* -------------------------------------------------- loading spinner */
  let loadTimer = null;
  function showLoader() {
    if (loadTimer) return;
    loadTimer = setTimeout(() => {
      loadTimer = null;
      ui.stageLoader.classList.add('visible');
    }, 300);
  }
  function hideLoader() {
    if (loadTimer) { clearTimeout(loadTimer); loadTimer = null; }
    ui.stageLoader.classList.remove('visible');
  }

  function setActive(i, force = false) {
    i = clamp(i);
    if (i === index && !force) return;
    // Reset rotation on previous slide
    if (index >= 0 && items[index]) items[index].style.transform = '';
    index = i;
    // Reset rotation for new slide
    rotation = 0;
    const d = items[i].dataset;
    ui.name.textContent = d.filename;
    ui.name.title = d.filename;
    ui.counter.textContent = (i + 1) + ' / ' + items.length;
    ui.details.textContent = ' • ' + d.dimensions.replace(/\s/g, '') + ' • ' + d.filesize;
    ui.date.textContent = ' • ' + d.modified;
    ui.pDims.textContent = d.dimensions;
    ui.pSize.textContent = d.filesize;
    ui.pDate.textContent = d.modified;
    ui.download.href = d.downloadUrl;
    ui.playBadge.hidden = d.kind !== 'video';
    thumbs.forEach((t, n) => t.setAttribute('aria-current', n === i ? 'true' : 'false'));
    history.replaceState(null, '', '#slide=' + i);
    warm(i + 1);
    warm(i - 1);
    // Show loading spinner if the image isn't already complete
    const img = items[i];
    if (img && d.kind === 'image') {
      if (img.complete) hideLoader();
      else {
        showLoader();
        const onDone = () => { hideLoader(); img.removeEventListener('load', onDone); img.removeEventListener('error', onDone); };
        img.addEventListener('load', onDone);
        img.addEventListener('error', onDone);
      }
    } else {
      hideLoader();
    }
  }

  function goTo(i, instant = false) {
    i = clamp(i);
    slider.scrollTo({ left: i * slider.clientWidth, behavior: instant ? 'auto' : 'smooth' });
    setActive(i, instant);
  }

  /* ---------------------------------------- local scroll-snap slider */
  function useFallback() {
    if (mode) return;
    mode = 'fallback';
    slider.classList.add('fallback');
    fallbackObserver = new IntersectionObserver((entries) => {
      entries.forEach((en) => { if (en.isIntersecting && mode === 'fallback') setActive(Number(en.target.dataset.index)); });
    }, { root: slider, threshold: 0.6 });
    items.forEach((img) => fallbackObserver.observe(img));
    requestAnimationFrame(() => goTo(Math.max(index, 0), true));
  }

  window.addEventListener('resize', () => { if (mode === 'fallback') goTo(index, true); });
  $('#fbPrev').addEventListener('click', () => goTo(index - 1));
  $('#fbNext').addEventListener('click', () => goTo(index + 1));

  const initial = parseInt((location.hash.match(/^#slide=(\d+)$/) || [])[1], 10);
  setActive(Number.isFinite(initial) ? initial : 0, true);

  useFallback();

  /* -------------------------------------------------- drawer & info popover */
  function setDrawer(open) {
    ui.drawer.classList.toggle('open', open);
    ui.drawer.inert = !open;
    ui.drawer.setAttribute('aria-hidden', String(!open));
    ui.gridBtn.setAttribute('aria-expanded', String(open));
    if (!open && ui.drawer.contains(document.activeElement)) ui.gridBtn.focus({ preventScroll: true });
    if (open) {
      thumbs.forEach((t, n) => { const im = t.firstElementChild; if (!im.getAttribute('src')) im.src = items[n].dataset.thumbUrl; });
      const current = thumbs[index];
      if (current) { current.scrollIntoView({ block: 'center' }); current.focus({ preventScroll: true }); }
    }
  }
  const drawerOpen = () => ui.drawer.classList.contains('open');
  function setFolderView(open) {
    if (open && drawerOpen()) setDrawer(false);
    document.body.classList.toggle('folder-view-active', open);
    ui.viewBtn.setAttribute('aria-pressed', String(open));
    const label = open ? 'Switch to slider view' : 'Switch to folder view';
    ui.viewBtn.setAttribute('aria-label', label);
    ui.viewBtn.title = label;
  }
  ui.viewBtn.addEventListener('click', () => setFolderView(!document.body.classList.contains('folder-view-active')));
  $('#folderGrid').addEventListener('click', (ev) => {
    const tile = ev.target.closest('.folder-item');
    if (!tile) return;
    const selectedIndex = Number(tile.dataset.index);
    setFolderView(false);
    requestAnimationFrame(() => goTo(selectedIndex, true));
  });
  function setInfo(open) {
    ui.infoPop.hidden = !open;
    ui.infoBtn.setAttribute('aria-expanded', String(open));
  }
  ui.gridBtn.addEventListener('click', () => setDrawer(!drawerOpen()));
  ui.infoBtn.addEventListener('click', (ev) => { ev.stopPropagation(); setInfo(ui.infoPop.hidden); });
  document.addEventListener('click', (ev) => { if (!ui.infoPop.hidden && !ui.infoPop.contains(ev.target)) setInfo(false); });
  ui.drawer.addEventListener('click', (ev) => {
    const btn = ev.target.closest('.thumb');
    if (!btn) return;
    goTo(Number(btn.dataset.index), true);
    setDrawer(false);
    setFolderView(false);
  });

  /* ------------------------------------------------------- video activation */
  let downX = 0, downY = 0;
  function openActiveVideo() {
    const d = items[index].dataset;
    if (d.kind !== 'video' || playerOpen()) return;
    const modal = document.createElement('quicktime-modal');
    modal.media = { src: d.videoUrl, download: d.downloadUrl, title: d.filename };
    document.body.appendChild(modal);
  }
  slider.addEventListener('pointerdown', (ev) => { downX = ev.clientX; downY = ev.clientY; });
  slider.addEventListener('click', (ev) => {
    if (ev.composedPath().some((node) => node instanceof HTMLElement && node.tagName === 'BUTTON')) return;
    if (Math.hypot(ev.clientX - downX, ev.clientY - downY) < 8) openActiveVideo(); // A click, not a swipe.
  });
  ui.playBadge.addEventListener('click', openActiveVideo);

  /* ----------------------------------------------------- keyboard shortcuts */
  document.addEventListener('keydown', (ev) => {
    if (playerOpen() || typingIn(ev.target) || ev.ctrlKey || ev.metaKey || ev.altKey) return;
    if (document.body.classList.contains('folder-view-active') && !['g', 'G', 'Escape'].includes(ev.key)) return;
    switch (ev.key) {
      case 'ArrowRight': ev.preventDefault(); goTo(index + 1); break;
      case 'ArrowLeft':  ev.preventDefault(); goTo(index - 1); break;
      case 'Home':       ev.preventDefault(); goTo(0); break;
      case 'End':        ev.preventDefault(); goTo(items.length - 1); break;
      case 'd': case 'D': ui.download.click(); break;
      case 'g': case 'G': setDrawer(!drawerOpen()); break;
      case 'Escape': setDrawer(false); setInfo(false); break;
      case 'Enter': case ' ':
        if ((ev.target === document.body || ev.target === slider) && items[index].dataset.kind === 'video') {
          ev.preventDefault();
          openActiveVideo();
        }
        break;
      case 's': case 'S': toggleSlideshow(); break;
      case 'c': case 'C': setFitMode('contain'); break;
      case 'v': case 'V': setFitMode('cover'); break;
      case 'f': case 'F': setFitMode('fill'); break;
      case 'r': case 'R': rotateImage(90); break;
      case 'l': case 'L': lockBtn.click(); break;
      default: break;
    }
  });

  /* ------------- video posters captured in the browser when ffmpeg is absent */
  function captureFrame(videoUrl) {
    return new Promise((resolve) => {
      const video = document.createElement('video');
      let settled = false;
      const finish = (result) => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        video.removeAttribute('src');
        video.load();
        resolve(result);
      };
      const timer = setTimeout(() => finish(null), 15000);
      video.muted = true;
      video.playsInline = true;
      video.preload = 'auto';
      video.addEventListener('error', () => finish(null), { once: true });
      video.addEventListener('loadedmetadata', () => {
        video.currentTime = Math.min(1, (video.duration || 0) / 2) || 0.01;
      }, { once: true });
      video.addEventListener('seeked', () => {
        try {
          const scale = Math.min(1, 1280 / (video.videoWidth || 1280));
          const canvas = document.createElement('canvas');
          canvas.width = Math.max(1, Math.round(video.videoWidth * scale));
          canvas.height = Math.max(1, Math.round(video.videoHeight * scale));
          canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
          const dims = video.videoWidth + ' × ' + video.videoHeight;
          canvas.toBlob((blob) => finish(blob ? { url: URL.createObjectURL(blob), dims } : null), 'image/jpeg', 0.82);
        } catch (err) {
          finish(null);
        }
      }, { once: true });
      video.src = videoUrl;
    });
  }

  const posterJobs = new Set();
  const posterQueue = [];
  const posterURLs = new Set();
  let capturing = false;
  async function queuePosters() {
    for (const n of [index, index + 1, index - 1]) {
      const img = items[n];
      if (!img || img.dataset.kind !== 'video' || posterJobs.has(n)) continue;
      posterJobs.add(n);
      posterQueue.push(img);
    }
    if (capturing) return;
    capturing = true;
    try {
      while (posterQueue.length) {
        const img = posterQueue.shift();
        // The server can fail to decode an individual video even with ffmpeg installed.
        if (img.dataset.poster === 'server') {
          try {
            const response = await fetch(img.src, { method: 'HEAD', cache: 'no-cache' });
            if (response.ok && (response.headers.get('Content-Type') || '').startsWith('image/jpeg')) continue;
          } catch (_) { continue; }
        }
        const frame = await captureFrame(img.dataset.videoUrl);
        if (!frame) continue;
        const i = Number(img.dataset.index);
        posterURLs.add(frame.url);
        img.src = frame.url;
        img.dataset.thumbUrl = frame.url;
        img.dataset.dimensions = frame.dims;
        if (mode === 'component' && typeof slider.refresh === 'function') {
          slider.refresh();
          slider.goTo(index, { instant: true });
        }
        const thumbImg = thumbs[i].firstElementChild;
        if (thumbImg.getAttribute('src')) thumbImg.src = frame.url;
        if (i === index) setActive(i, true);
      }
    } finally { capturing = false; }
  }
  slider.addEventListener('slide-end', queuePosters);
  new MutationObserver(queuePosters).observe(ui.name, { childList: true });
  queuePosters();
  window.addEventListener('pagehide', (ev) => {
    if (!ev.persisted) posterURLs.forEach((src) => URL.revokeObjectURL(src));
  });
})();

/* ==========================================================================
   <quicktime-modal>: QuickTime-style player overlay around a native <video>
   ========================================================================== */
(() => {
  'use strict';
  const svg = (d) => '<svg viewBox="0 0 24 24" aria-hidden="true">' + d + '</svg>';
  const ICON = {
    play:    svg('<path d="M7 4.5v15l12.500-7.500z"/>'),
    pause:   svg('<path d="M6.500 4.500h4v15h-4zM13.500 4.500h4v15h-4z"/>'),
    volume:  svg('<path d="M4 9.500v5h3.500l4.500 4v-13l-4.500 4z"/><path d="M15 8.200a5 5 0 0 1 0 7.600l1.200 1.400a6.800 6.800 0 0 0 0-10.400z"/>'),
    muted:   svg('<path d="M4 9.500v5h3.500l4.500 4v-13l-4.500 4z"/><path d="m15.200 9.300 1.500-1.300 2 2.200 2-2.200 1.400 1.300-2.100 2.300 2.100 2.300-1.400 1.300-2-2.200-2 2.200-1.500-1.300 2.200-2.300z"/>'),
    pip:     svg('<path d="M3 5h18v8h-2V7H5v10h5v2H3z"/><path d="M12 14h9v6h-9z"/>'),
    download: svg('<path d="M11 4h2v8.200l3-3 1.400 1.400-5.400 5.400-5.400-5.400L8 9.200l3 3z"/><path d="M5 18h14v2H5z"/>'),
    fsEnter: svg('<path d="M4 4h6v2H6v4H4zM14 4h6v6h-2V6h-4zM4 14h2v4h4v2H4zM18 14h2v6h-6v-2h4z"/>'),
    fsExit:  svg('<path d="M8 4h2v6H4V8h4zM14 4h2v4h4v2h-6zM4 14h6v6H8v-4H4zM14 14h6v2h-4v4h-2z"/>'),
    close:   svg('<path d="m6.400 5 5.600 5.600L17.600 5 19 6.400 13.400 12l5.600 5.600-1.400 1.400-5.600-5.600L6.400 19 5 17.600 10.600 12 5 6.400z"/>'),
  };
  const fmt = (seconds) => {
    const s = Math.max(0, Math.floor(Number.isFinite(seconds) ? seconds : 0));
    const pad = (n) => String(n).padStart(2, '0');
    const h = Math.floor(s / 3600);
    return (h > 0 ? pad(h) + ':' : '') + pad(Math.floor((s % 3600) / 60)) + ':' + pad(s % 60);
  };

  class QuickTimeModal extends HTMLElement {
    connectedCallback() {
      if (this._built) return;
      this._built = true;
      const media = this.media || {};
      this._returnFocus = document.activeElement;
      this._background = Array.from(document.body.children).filter((el) => el !== this)
        .map((el) => [el, el.inert]);
      this._background.forEach(([el]) => { el.inert = true; });
      this.state = {
        isPlaying: false, currentTime: 0, duration: 0, buffered: 0, volume: 1,
        isMuted: false, isFullscreen: false, isPiPActive: false, isControlsVisible: true,
      };

      this.className = 'quicktime-modal';
      this.setAttribute('role', 'dialog');
      this.setAttribute('aria-modal', 'true');
      this.setAttribute('aria-label', 'Video player');
      this.innerHTML = '<div class="qt-stage">'
        + '<video playsinline preload="metadata"></video>'
        + '<div class="qt-top"><span class="qt-title"></span>'
        + '<button class="qt-btn qt-close" type="button" aria-label="Close player (Escape)">' + ICON.close + '</button></div>'
        + '<div class="quicktime-controls">'
        + '<button class="qt-btn qt-play" type="button" aria-label="Play">' + ICON.play + '</button>'
        + '<span class="qt-time qt-elapsed">00:00</span>'
        + '<div class="qt-scrub" role="slider" tabindex="0" aria-label="Seek" aria-valuemin="0" aria-valuemax="0" aria-valuenow="0">'
        + '<div class="qt-track"><div class="qt-buffered"></div><div class="qt-progress"></div></div><div class="qt-thumb"></div></div>'
        + '<span class="qt-time qt-remaining">-00:00</span>'
        + '<div class="qt-actions">'
        + '<div class="qt-volume"><button class="qt-btn qt-mute" type="button" aria-label="Mute">' + ICON.volume + '</button>'
        + '<input class="qt-vol" type="range" min="0" max="1" step="0.05" value="1" aria-label="Volume"></div>'
        + '<button class="qt-btn qt-pip" type="button" aria-label="Picture in Picture">' + ICON.pip + '</button>'
        + '<a class="qt-btn qt-download" download aria-label="Download video">' + ICON.download + '</a>'
        + '<button class="qt-btn qt-fs" type="button" aria-label="Full screen">' + ICON.fsEnter + '</button>'
        + '</div></div></div>';

      const q = (sel) => this.querySelector(sel);
      const el = this.el = {
        stage: q('.qt-stage'), video: q('video'), title: q('.qt-title'), close: q('.qt-close'),
        controls: q('.quicktime-controls'), play: q('.qt-play'), elapsed: q('.qt-elapsed'), remaining: q('.qt-remaining'),
        scrub: q('.qt-scrub'), buffered: q('.qt-buffered'), progress: q('.qt-progress'), thumb: q('.qt-thumb'),
        mute: q('.qt-mute'), vol: q('.qt-vol'), pip: q('.qt-pip'), download: q('.qt-download'), fs: q('.qt-fs'),
      };
      const video = el.video;
      el.title.textContent = media.title || '';
      el.download.href = media.download || media.src || '';
      if (media.title) el.download.setAttribute('download', media.title);
      if (!document.pictureInPictureEnabled || typeof video.requestPictureInPicture !== 'function') el.pip.hidden = true;
      if (!(el.stage.requestFullscreen || el.stage.webkitRequestFullscreen || video.webkitEnterFullscreen)) el.fs.hidden = true;

      // One AbortController removes every listener on dismissal.
      this._abort = new AbortController();
      const on = (target, type, handler, extra) => target.addEventListener(type, handler, Object.assign({ signal: this._abort.signal }, extra));
      const state = this.state;
      const sync = (patch) => { Object.assign(state, patch); this._render(); };

      /* -- native video events drive the state -- */
      on(video, 'loadedmetadata', () => sync({ duration: Number.isFinite(video.duration) ? video.duration : 0 }));
      on(video, 'durationchange', () => sync({ duration: Number.isFinite(video.duration) ? video.duration : 0 }));
      on(video, 'timeupdate', () => { if (!this._scrubbing) sync({ currentTime: video.currentTime }); });
      on(video, 'progress', () => this._readBuffered());
      on(video, 'play', () => { sync({ isPlaying: true }); this._showControls(); });
      on(video, 'pause', () => { sync({ isPlaying: false }); this._showControls(); });
      on(video, 'ended', () => { sync({ isPlaying: false }); this._showControls(); });
      on(video, 'volumechange', () => sync({ volume: video.volume, isMuted: video.muted || video.volume === 0 }));
      on(video, 'enterpictureinpicture', () => sync({ isPiPActive: true }));
      on(video, 'leavepictureinpicture', () => sync({ isPiPActive: false }));
      on(video, 'error', () => {
        if (!video.getAttribute('src') || q('.qt-error')) return;
        const box = document.createElement('div');
        box.className = 'qt-error';
        box.textContent = 'This video format cannot be played in the browser. Use the download button to save the original file.';
        el.stage.insertBefore(box, el.controls);
        this._showControls();
      });

      /* -- hover-activated controls with inactivity auto-hide -- */
      let controlsHiddenAtPress = false;
      let lastPointerType = 'mouse';
      on(el.stage, 'pointerdown', (ev) => {
        if (document.activeElement instanceof HTMLElement && this.contains(document.activeElement)) document.activeElement.blur();
        controlsHiddenAtPress = !state.isControlsVisible;
        lastPointerType = ev.pointerType;
        this._showControls();
      }, { capture: true });
      on(el.stage, 'pointermove', () => this._showControls());
      on(el.stage, 'mouseenter', () => this._showControls());
      on(el.stage, 'mouseleave', () => this._hideControls());
      on(el.controls, 'input', () => this._showControls());
      on(this, 'focusin', () => this._showControls());

      /* -- transport -- */
      const togglePlay = () => { if (video.paused || video.ended) video.play().catch(() => {}); else video.pause(); };
      on(el.play, 'click', togglePlay);
      on(video, 'click', () => {
        if (lastPointerType === 'touch' && controlsHiddenAtPress) return; // First tap only reveals the controls.
        togglePlay();
      });

      /* -- scrubber: mouse and touch through pointer events -- */
      const seekFromPointer = (ev) => {
        const rect = el.scrub.getBoundingClientRect();
        const ratio = Math.min(Math.max((ev.clientX - rect.left) / (rect.width || 1), 0), 1);
        const time = ratio * (state.duration || 0);
        if (!Number.isFinite(time) || !Number.isFinite(video.duration) || video.readyState < 1) return;
        video.currentTime = time;
        sync({ currentTime: time });
      };
      on(el.scrub, 'pointerdown', (ev) => {
        if (ev.button !== undefined && ev.button !== 0) return;
        this._scrubbing = true;
        el.scrub.classList.add('dragging');
        el.scrub.setPointerCapture(ev.pointerId);
        seekFromPointer(ev);
      });
      on(el.scrub, 'pointermove', (ev) => { if (this._scrubbing) seekFromPointer(ev); });
      const endScrub = () => { this._scrubbing = false; el.scrub.classList.remove('dragging'); this._showControls(); };
      on(el.scrub, 'pointerup', endScrub);
      on(el.scrub, 'pointercancel', endScrub);

      /* -- volume, PiP, fullscreen, close -- */
      on(el.mute, 'click', () => {
        video.muted = !state.isMuted;
        if (!video.muted && video.volume === 0) video.volume = 0.5;
      });
      on(el.vol, 'input', () => { video.volume = Number(el.vol.value); video.muted = video.volume === 0; });
      on(el.pip, 'click', () => {
        const done = state.isPiPActive ? document.exitPictureInPicture() : video.requestPictureInPicture();
        if (done && done.catch) done.catch(() => {});
      });
      const toggleFullscreen = () => {
        const active = document.fullscreenElement || document.webkitFullscreenElement;
        if (active) {
          (document.exitFullscreen || document.webkitExitFullscreen).call(document);
        } else if (el.stage.requestFullscreen) {
          el.stage.requestFullscreen().catch(() => {});
        } else if (el.stage.webkitRequestFullscreen) {
          el.stage.webkitRequestFullscreen();
        } else if (video.webkitEnterFullscreen) {
          video.webkitEnterFullscreen(); // iPhone Safari: native fullscreen only.
        }
      };
      const onFsChange = () => sync({ isFullscreen: (document.fullscreenElement || document.webkitFullscreenElement) === el.stage });
      on(document, 'fullscreenchange', onFsChange);
      on(document, 'webkitfullscreenchange', onFsChange);
      on(el.fs, 'click', toggleFullscreen);
      on(video, 'dblclick', toggleFullscreen);
      on(el.close, 'click', () => this.close());

      /* -- keyboard (capture phase, so the viewer underneath never reacts) -- */
      on(document, 'keydown', (ev) => {
        if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
        const onVolume = ev.target === el.vol;
        const onButton = ev.target instanceof HTMLElement && /^(BUTTON|A)$/.test(ev.target.tagName);
        const seekBy = (delta) => { video.currentTime = Math.min(Math.max(video.currentTime + delta, 0), state.duration || 0); };
        let handled = true;
        switch (ev.key) {
          case 'Escape': this.close(); break;
          case ' ': case 'k': case 'K': if (ev.key === ' ' && onButton) { handled = false; } else { togglePlay(); } break;
          case 'ArrowLeft':  if (onVolume) handled = false; else seekBy(-5); break;
          case 'ArrowRight': if (onVolume) handled = false; else seekBy(5); break;
          case 'ArrowUp':    if (onVolume) handled = false; else { video.muted = false; video.volume = Math.min(1, video.volume + 0.1); } break;
          case 'ArrowDown':  if (onVolume) handled = false; else video.volume = Math.max(0, video.volume - 0.1); break;
          case 'm': case 'M': video.muted = !video.muted; break;
          case 'f': case 'F': toggleFullscreen(); break;
          case 'Tab': {
            this._showControls();
            const targets = Array.from(this.querySelectorAll('button,a[href],input,[tabindex="0"]'))
              .filter((el) => !el.hidden && !el.disabled && el.getClientRects().length);
            const first = targets[0], last = targets[targets.length - 1];
            if (ev.shiftKey && document.activeElement === first) last.focus();
            else if (!ev.shiftKey && document.activeElement === last) first.focus();
            else handled = false;
            break;
          }
          case 'Enter': handled = false; break;
          default: handled = false; break; // Not ours: keep browser defaults (F5, F12...).
        }
        this._showControls();
        ev.stopPropagation();
        if (handled) ev.preventDefault();
      }, { capture: true });

      video.src = media.src || '';
      this._render();
      el.play.focus({ preventScroll: true });
      video.play().catch(() => {}); // Opened by a click, so autoplay is permitted.
    }

    disconnectedCallback() {
      if (!this._built || this._closed) return;
      this._closed = true;
      clearTimeout(this._hideTimer);
      this._abort.abort();
      const video = this.el.video;
      video.pause();
      if (document.pictureInPictureElement === video) document.exitPictureInPicture().catch(() => {});
      video.removeAttribute('src'); // Stops the network stream and frees the decoder.
      video.load();
      this._background.forEach(([el, inert]) => { el.inert = inert; });
      if (this._returnFocus && this._returnFocus.isConnected) this._returnFocus.focus({ preventScroll: true });
    }

    close() {
      if ((document.fullscreenElement || document.webkitFullscreenElement) === this.el.stage) {
        (document.exitFullscreen || document.webkitExitFullscreen).call(document);
      }
      this.remove();
    }

    _readBuffered() {
      const video = this.el.video;
      let end = 0;
      for (let i = 0; i < video.buffered.length; i++) {
        if (video.buffered.start(i) <= video.currentTime + 0.25) end = Math.max(end, video.buffered.end(i));
      }
      this.state.buffered = end;
      this._render();
    }

    _showControls() {
      this.state.isControlsVisible = true;
      clearTimeout(this._hideTimer);
      // Paused video keeps its controls; playing video hides them after 2.5s idle.
      if (this.state.isPlaying) this._hideTimer = setTimeout(() => this._hideControls(), 2500);
      this._render();
    }

    _hideControls() {
      if (!this.state.isPlaying || this._scrubbing || this.matches(':focus-within')) return;
      clearTimeout(this._hideTimer);
      this.state.isControlsVisible = false;
      this._render();
    }

    _render() {
      const s = this.state;
      const el = this.el;
      const pct = (value) => (s.duration > 0 ? Math.min(100, (value / s.duration) * 100) : 0) + '%';
      this.classList.toggle('controls-hidden', !s.isControlsVisible);
      if (this._wasPlaying !== s.isPlaying) {
        this._wasPlaying = s.isPlaying;
        el.play.innerHTML = s.isPlaying ? ICON.pause : ICON.play;
        el.play.setAttribute('aria-label', s.isPlaying ? 'Pause' : 'Play');
      }
      if (this._wasMuted !== s.isMuted) {
        this._wasMuted = s.isMuted;
        el.mute.innerHTML = s.isMuted ? ICON.muted : ICON.volume;
        el.mute.setAttribute('aria-label', s.isMuted ? 'Unmute' : 'Mute');
      }
      if (this._wasFullscreen !== s.isFullscreen) {
        this._wasFullscreen = s.isFullscreen;
        el.fs.innerHTML = s.isFullscreen ? ICON.fsExit : ICON.fsEnter;
        el.fs.setAttribute('aria-label', s.isFullscreen ? 'Exit full screen' : 'Full screen');
      }
      el.elapsed.textContent = fmt(s.currentTime);
      el.remaining.textContent = '-' + fmt(s.duration - s.currentTime);
      el.progress.style.width = pct(s.currentTime);
      el.thumb.style.left = pct(s.currentTime);
      el.buffered.style.width = pct(s.buffered);
      el.scrub.setAttribute('aria-valuemax', String(Math.floor(s.duration)));
      el.scrub.setAttribute('aria-valuenow', String(Math.floor(s.currentTime)));
      el.scrub.setAttribute('aria-valuetext', fmt(s.currentTime) + ' of ' + fmt(s.duration));
      if (document.activeElement !== el.vol) el.vol.value = String(s.isMuted ? 0 : s.volume);
      el.pip.setAttribute('aria-pressed', String(s.isPiPActive));
    }
  }

  if (!customElements.get('quicktime-modal')) customElements.define('quicktime-modal', QuickTimeModal);
})();
</script>
</body>
</html>
<?php
}
