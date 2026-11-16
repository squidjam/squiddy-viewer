<?php
declare(strict_types=1);

/**
 * Copy the CONFIGURATION block from the top of index.php, fill in your values,
 * and keep this file *outside* version control. index.php is the deployable
 * artefact and its config block is what actually runs; this file exists only as
 * a reference sheet so you can see every tunable in one place.
 */

// --- Google OAuth 2.0 (required) -------------------------------------------
define('GOOGLE_CLIENT_ID',     'YOUR_CLIENT_ID.apps.googleusercontent.com');
define('GOOGLE_CLIENT_SECRET', 'YOUR_CLIENT_SECRET');
define('GOOGLE_REDIRECT_URI',  'https://your-domain.com/index.php?action=oauth_callback');

// --- Single-account access control (required) ------------------------------
define('ALLOWED_EMAIL',        'your.personal.email@gmail.com');
define('ALLOWED_GOOGLE_SUB',   '');   // optional second lock

// --- Archive location ------------------------------------------------------
define('PHOTOS_BASE_DIR',      realpath(__DIR__ . '/../files') ?: '');

// --- Session and transport -------------------------------------------------
define('SESSION_NAME',          '__Host-PhotoVaultSess');
define('SESSION_TTL_SECONDS',   86400);
define('OAUTH_TTL_SECONDS',     600);
define('ALLOW_INSECURE_LOCALHOST', false);   // never enable in production

// --- Media handling --------------------------------------------------------
define('ENABLE_VIEW_RESIZE',   true);
define('VIEW_MAX_DIMENSION',   2048);
define('THUMB_MAX_DIMENSION',  480);
define('MAX_DECODE_PIXELS',    40000000);
define('FFMPEG_PATH',          '');
define('ALLOWED_EXTENSIONS',       ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif']);
define('ALLOWED_VIDEO_EXTENSIONS', ['mp4', 'm4v', 'mov', 'webm']);
