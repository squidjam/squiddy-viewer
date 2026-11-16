<?php
declare(strict_types=1);

/**
 * Child process spawned by run_app() to execute the module in isolation.
 * The module may call exit() freely; this process captures the result and
 * returns it as JSON on stdout so the parent test runner survives.
 */

// Restore the superglobals from the parent's environment.
$_SERVER = json_decode(getenv('VIEWER_TEST_SERVER') ?: '[]', true) ?: [];
$_GET    = json_decode(getenv('VIEWER_TEST_GET') ?: '[]', true) ?: [];
$_POST   = json_decode(getenv('VIEWER_TEST_POST') ?: '[]', true) ?: [];
$_COOKIE = json_decode(getenv('VIEWER_TEST_COOKIE') ?: '[]', true) ?: [];

$authenticated = (getenv('VIEWER_TEST_AUTHENTICATED') ?: '0') === '1';
$testRoot = getenv('VIEWER_TEST_ROOT') ?: '';

// Set up a test session.
ini_set('session.use_strict_mode', '0');
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
ini_set('session.save_path', sys_get_temp_dir());
session_name('VIEWERTEST');
session_id(str_repeat('a', 32));
session_start();
$_SESSION = [];
if ($authenticated) {
    $_SESSION['authenticated'] = true;
    $_SESSION['user_email']    = 'viewer@example.com';
    $_SESSION['user_name']     = 'Test Owner';
    $_SESSION['user_avatar']   = '';
    $_SESSION['user_sub']      = '1234567890';
    $_SESSION['created_at']    = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['csrf_token']    = str_repeat('b', 64);
}

// Define the test sentinel so the module uses throw instead of exit where possible.
define('VIEWER_TEST_EXIT_SENTINEL', true);

$app = getenv('VIEWER_APP') ?: '';
if ($app === '' || !is_file($app)) {
    echo json_encode(['status' => 500, 'body' => 'app not found', 'sentinel' => null]);
    exit(0);
}

// Copy to the fixture viewer directory.
$viewer = $testRoot . '/viewer';
@mkdir($viewer, 0777, true);
$copy = $viewer . '/index.php';
@copy($app, $copy);

$GLOBALS['__TEST_SENTINEL'] = null;
$body = '';
ob_start();
set_error_handler(static function (int $no): bool {
    return in_array($no, [E_WARNING, E_USER_WARNING, E_NOTICE, E_USER_NOTICE, E_DEPRECATED], true);
});

/**
 * Shutdown handler ensures we always emit JSON even when the module calls exit().
 * The $finished flag prevents it from running when the normal flow or exception
 * handler already produced output.
 */
$finished = false;
register_shutdown_function(function () use ($copy, &$finished) {
    if ($finished) {
        return;
    }
    $shutdownBody = (string) ob_get_clean();
    restore_error_handler();
    if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();

    $status = $GLOBALS['__TEST_SENTINEL'] ?? http_response_code() ?: 200;
    echo json_encode([
        'status' => (int) $status,
        'body' => $shutdownBody,
        'sentinel' => $GLOBALS['__TEST_SENTINEL'],
    ]);
});

try {
    include $copy;
} catch (Throwable $e) {
    $body = (string) ob_get_clean();
    restore_error_handler();
    if (preg_match('/^__EXIT_(\d+)$/', (string) $e->getMessage(), $m) === 1) {
        $GLOBALS['__TEST_SENTINEL'] = (int) $m[1];
        $finished = true;
        echo json_encode(['status' => (int) $m[1], 'body' => $body, 'sentinel' => (int) $m[1]]);
    } else {
        $finished = true;
        echo json_encode(['status' => 500, 'body' => $body . ': ' . $e->getMessage(), 'sentinel' => null]);
    }
    exit(0);
}

$body = (string) ob_get_clean();
restore_error_handler();
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$finished = true;
$status = $GLOBALS['__TEST_SENTINEL'] ?? http_response_code() ?: 200;
echo json_encode(['status' => (int) $status, 'body' => $body, 'sentinel' => $GLOBALS['__TEST_SENTINEL']]);
exit(0);
