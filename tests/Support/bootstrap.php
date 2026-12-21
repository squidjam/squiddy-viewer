<?php
declare(strict_types=1);

/**
 * Application harness: a fake web context around index.php.
 *
 * Includes the real module as a CLI script and captures what it emits. Assertions
 * live in the runner (see Support/functions.php and app.runner.php).
 *
 *   php tests/app.runner.php
 */

putenv('VIEWER_APP=' . (getenv('VIEWER_APP') ?: dirname(dirname(__DIR__)) . '/index.php'));
putenv('VIEWER_TEST_ROOT=' . (getenv('VIEWER_TEST_ROOT') ?: dirname(__DIR__) . '/fixtures/root'));

require __DIR__ . '/functions.php';

/**
 * Absolute path of the module under test. index.php is the deployed name;
 * index.php.txt is accepted so the checks can also run on a repository checkout
 * where the file has not been renamed yet.
 */
function app_source(): string
{
    $env = getenv('VIEWER_APP');
    $candidates = [];
    if (is_string($env) && $env !== '') {
        $candidates[] = $env;
    }
    $candidates[] = dirname(dirname(__DIR__)) . '/index.php';
    $candidates[] = dirname(dirname(__DIR__)) . '/index.php.txt';
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }
    fwrite(STDERR, "app_source(): cannot find index.php under " . dirname(__DIR__) . "\n");
    exit(2);
}

function viewer_test_root(): string
{
    return (string) getenv('VIEWER_TEST_ROOT');
}

/** Deterministic session id for the authenticated harness. */
function viewer_test_session_id(): string
{
    return str_repeat('a', 32);
}

function viewer_test_start_session(bool $authenticated): void
{
    ini_set('session.use_strict_mode', '0'); // a fixed id is presented on purpose
    ini_set('session.use_cookies', '0');
    ini_set('session.cache_limiter', '');
    ini_set('session.save_path', sys_get_temp_dir());
    foreach (['php', 'sid'] as $probe) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            break;
        }
        session_name('VIEWERTEST' . strtoupper($probe));
        session_id(viewer_test_session_id());
        session_start();
    }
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
}

/**
 * Run one request through the module in a child PHP process so that bare exit()
 * calls in the module cannot kill the test runner.
 *
 * @param array<string,string> $server  extra $_SERVER entries
 * @param array<string,mixed>  $get     $_GET contents
 * @param array<string,mixed>  $post    $_POST contents
 * @param array<string,mixed>  $cookies $_COOKIE contents
 * @return array{status:int,body:string,sentinel:?string}
 */
function run_app(
    array $server = [],
    array $get = [],
    array $post = [],
    array $cookies = [],
    ?string $configPath = null
): array
{
    $root   = viewer_test_root();
    $module = app_source();
    $viewer = $root . '/viewer';
    if (!is_dir($viewer) && !@mkdir($viewer, 0777, true) && !is_dir($viewer)) {
        fwrite(STDERR, "cannot create $viewer\n");
        exit(2);
    }
    $mockPhotos = $viewer . '/mock_photos';
    if (!is_dir($mockPhotos)) {
        @mkdir($mockPhotos, 0777, true);
    }
    foreach (['guide.md', 'notes.txt'] as $document) {
        $fixture = $root . '/files/' . $document;
        if (is_file($fixture)) {
            @copy($fixture, $mockPhotos . '/' . $document);
        }
    }
    $copy = $viewer . '/index.php';
    if (!is_file($copy) || filesize($copy) !== filesize($module) || filemtime($copy) !== filemtime($module)) {
        if (!@copy($module, $copy)) {
            fwrite(STDERR, "cannot copy $module to $copy\n");
            exit(2);
        }
    }

    $authenticated = ($server['HTTP_X_TEST_SESSION'] ?? 'keep') !== 'drop';
    $action        = isset($get['action']) && is_string($get['action']) ? $get['action'] : null;

    $_SERVER = array_merge([
        'REQUEST_METHOD'      => 'GET',
        'REMOTE_ADDR'         => '127.0.0.1',
        'SERVER_NAME'         => 'localhost',
        'SERVER_PORT'         => '443',
        'HTTPS'               => 'on',   // phase 2 drives this off explicitly to test the gate
        'SCRIPT_NAME'         => '/index.php',
        'PHP_SELF'            => '/index.php',
        'HTTP_HOST'           => 'localhost',
        'HTTP_USER_AGENT'     => 'squiddy-viewer test harness',
        'DOCUMENT_ROOT'       => $viewer,
        'HTTP_ACCEPT'         => 'text/html,application/xhtml+xml',
        'HTTP_SEC_FETCH_MODE' => 'navigate',
        'HTTP_X_TEST_SESSION' => 'keep',
    ], $server);
    /* The module dispatches on $_GET['action']; PATH_INFO keeps the request honest too. */
    if ($action === null) {
        unset($_SERVER['PATH_INFO'], $_SERVER['ORIG_PATH_INFO'], $_SERVER['QUERY_STRING']);
    } else {
        $_SERVER['PATH_INFO']   = '/' . $action;
        $_SERVER['QUERY_STRING'] = http_build_query($get, '', '&', PHP_QUERY_RFC3986);
    }
    $_GET     = $get;
    $_POST    = $post;
    $_REQUEST = array_merge($get, $post);
    $_COOKIE  = $cookies;

    // Serialize the environment for the child process.
    $env = [
        'VIEWER_APP' => $module,
        'VIEWER_TEST_ROOT' => $root,
        'SQUIDDY_VIEWER_CONFIG' => $configPath ?? ($root . '/viewer-test-config.php'),
        'VIEWER_TEST_ACTION' => $action ?? '',
        'VIEWER_TEST_AUTHENTICATED' => $authenticated ? '1' : '0',
        'VIEWER_TEST_SERVER' => json_encode($_SERVER),
        'VIEWER_TEST_GET' => json_encode($_GET),
        'VIEWER_TEST_POST' => json_encode($_POST),
        'VIEWER_TEST_COOKIE' => json_encode($_COOKIE),
    ];

    $phpBin = PHP_BINARY;
    $embedScript = __DIR__ . '/../tools/embed.php';
    $cmd = "$phpBin \"$embedScript\"";

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes, null, $env);
    if (!is_resource($proc)) {
        fwrite(STDERR, "cannot spawn child process for $cmd\n");
        return ['status' => 500, 'body' => '', 'sentinel' => null];
    }
    fclose($pipes[0]); // close stdin
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    if ($exitCode !== 0 && $exitCode !== 255) {
        fwrite(STDERR, "embed.php exited with $exitCode: $stderr\n");
    }

    // Parse the JSON response from the child.
    $result = json_decode($stdout, true);
    if (is_array($result) && isset($result['status'])) {
        return [
            'status' => (int) $result['status'],
            'body' => (string) ($result['body'] ?? ''),
            'sentinel' => array_key_exists('sentinel', $result) ? (int) $result['sentinel'] : null,
        ];
    }

    // Fallback: try to extract status from stderr.
    if (preg_match('/^(\d{3})$/', trim($stderr), $m)) {
        return ['status' => (int) $m[1], 'body' => (string) $stdout, 'sentinel' => null];
    }

    return ['status' => 500, 'body' => (string) $stdout . $stderr, 'sentinel' => null];
}

function request(string $action, array $get = [], array $server = [], array $post = []): array
{
    return run_app($server, array_merge(['action' => $action], $get), $post);
}
