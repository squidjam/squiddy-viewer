<?php
declare(strict_types=1);

define('GOOGLE_CLIENT_ID', 'test-client-id');
define('GOOGLE_CLIENT_SECRET', 'test-client-secret');
define('GOOGLE_REDIRECT_URI', 'https://localhost/index.php?action=oauth_callback');
define('ALLOWED_EMAIL', 'viewer@example.com');
define('ALLOWED_GOOGLE_SUB', '');
define('PHOTOS_BASE_DIR', realpath(__DIR__ . '/files') ?: '');
define('SESSION_NAME', '__Host-PhotoVaultSess');
define('SESSION_TTL_SECONDS', 86400);
define('ENABLE_VIEW_RESIZE', true);
define('VIEW_MAX_DIMENSION', 2048);
define('THUMB_MAX_DIMENSION', 480);
define('ALLOWED_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif']);
define('ALLOWED_VIDEO_EXTENSIONS', ['mp4', 'm4v', 'mov', 'webm']);
define('ALLOWED_DOCUMENT_EXTENSIONS', ['txt', 'md']);
define('ENABLE_THEME_ADDON', true);
define('FFMPEG_PATH', '');
define('ALLOW_INSECURE_LOCALHOST', false);
define('DEV_MODE', true);
define('OAUTH_TTL_SECONDS', 600);
define('MAX_DECODE_PIXELS', 40000000);
