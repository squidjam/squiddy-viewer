# Specification & Implementation Prompt: Single-File Secure PHP Image Explorer (`index.php`)

> **Instructions for the Implementing AI:**  
> You are tasked with building a **complete, production-ready, single-file PHP application (`index.php`)** that functions as an authenticated folder explorer and full-viewport photo viewer. Follow every architectural rule, security constraint, and UI specification in this document **literally**. Do not introduce external PHP libraries (no Composer), do not split the code into multiple files, and do not substitute third-party slider libraries.

---

## 1. Architectural Validation & Corrected Assumptions

Before writing code, adhere to these five architectural clarifications that prevent common implementation bugs:

1. **Sibling Directory Isolation (`./photos/files` vs. `./photos/viewer`) — VALIDATED & REQUIRED:**
   - Hosting `index.php` inside `./photos/viewer/` (set as the web server's public `DocumentRoot`) while storing all images in the sibling directory `./photos/files/` (outside the public web root) is **architecturally ideal**.
   - **Consequence:** Browsers cannot access images directly via relative paths like `<img src="../files/pic.jpg">`. Every image preview and download **must** be routed through `index.php` (`?action=stream&path=...` and `?action=download&path=...`), guaranteeing that PHP verifies the authenticated session before streaming a single byte.

2. **`squidjam/FlexSlider` vs. Legacy jQuery FlexSlider — CRITICAL ANTI-HALLUCINATION RULE:**
   - `https://github.com/squidjam/FlexSlider` (`https://squidjam.github.io/FlexSlider/`) is **NOT** WooCommerce's legacy jQuery `.flexslider()` plugin. It is a **dependency-free Web Component** (`<flex-slider>`) that wraps plain `<img>` elements directly inside `<flex-slider>...</flex-slider>`.
   - **Do NOT** load jQuery, and **do NOT** generate `<ul class="slides"><li>...</li></ul>` jQuery boilerplate.
   - Load the `squidjam/FlexSlider` module script (or inline/vendor its exact `<flex-slider>` custom element code) and wrap standard `<img>` tags inside `<flex-slider>`.

3. **Zero-Dependency Google OAuth 2.0:**
   - Because the entire application must live in a single `index.php` file, **do not** use `google/apiclient` or Composer. Implement the standard OAuth 2.0 Authorization Code Flow using PHP's built-in `ext-curl` and `json` extensions.

4. **Session Cookie `SameSite` Trap on OAuth Callbacks:**
   - Setting `session.cookie_samesite = Strict` causes browsers to drop the session cookie when Google redirects back to your callback URL, breaking CSRF `state` verification. You **must** configure session cookies with `SameSite=Lax`, `Secure=true`, and `HttpOnly=true`.

5. **Mobile Memory & Bandwidth Protection (Viewport Resizing vs. Original Download):**
   - Loading dozens of raw 8–15 MB camera JPEGs into `<flex-slider>` simultaneously can crash mobile browsers.
   - When `ext-gd` is available, `?action=stream` should serve a high-quality, EXIF-oriented, viewport-optimized JPEG/WebP (`max-dimension: 2048px`, quality `85`) cached in `sys_get_temp_dir()`, while `?action=download` **always** streams the untouched, full-resolution original file from disk. If `ext-gd` is not installed, fall back gracefully to streaming the original file.

---

## 2. Directory Structure & Environment Requirements

### Server Layout
```text
parent_folder/
└── photos/
    ├── files/                  <-- PHOTO_ROOT (Outside public web root; inaccessible via direct URL)
    │   ├── 2025-Trips/
    │   │   ├── Barcelona/
    │   │   │   ├── IMG_001.jpg
    │   │   │   └── IMG_002.webp
    │   │   └── cover.png
    │   └── family_portrait.jpg
    └── viewer/                 <-- Web Server Public DocumentRoot
        └── index.php           <-- The ONLY application file

```

### Runtime Requirements

* **PHP:** `8.1` or higher.
* **Required PHP Extensions:** `curl`, `fileinfo`, `json`, `session` (optional: `gd` for viewport-sized caching, `exif` for JPEG auto-rotation).
* **Optional Binary:** `ffmpeg` for server-side video poster frame extraction.
* **HTTPS:** Required in production for Google OAuth 2.0 redirect URIs and `Secure` session cookies.

---

## 3. Configuration Block (`index.php` Top Section)

Place all configurable constants at the very top of `index.php` inside a clearly documented `CONFIGURATION` block so the owner can paste credentials without touching application logic:

```php
<?php
declare(strict_types=1);

// ============================================================================
// 1. CONFIGURATION (EDIT THESE VALUES BEFORE DEPLOYMENT)
// ============================================================================
define('GOOGLE_CLIENT_ID',     'YOUR_CLIENT_ID.apps.googleusercontent.com');
define('GOOGLE_CLIENT_SECRET', 'YOUR_CLIENT_SECRET');
define('GOOGLE_REDIRECT_URI',  'https://your-domain.com/index.php?action=oauth_callback');

// Strict single-user access control: ONLY this Google account may sign in.
define('ALLOWED_EMAIL',        'your.personal.email@gmail.com');
// Optional second lock: set to your Google numeric 'sub' ID after first login, or leave empty ''
define('ALLOWED_GOOGLE_SUB',   '');

// Absolute path to the sibling photos directory (resolved via realpath)
define('PHOTOS_BASE_DIR',      realpath(__DIR__ . '/../files') ?: '');

// Session & Security Settings
define('SESSION_NAME',             '__Host-PhotoVaultSess'); // __Host- prefix dropped automatically on plain HTTP
define('SESSION_TTL_SECONDS',      86400); // 24 hours idle AND absolute timeout
define('OAUTH_TTL_SECONDS',        600);   // OAuth transaction lifetime
define('ALLOW_INSECURE_LOCALHOST', false); // Development escape hatch — never enable in production

// Media handling
define('ENABLE_VIEW_RESIZE',   true);  // Resize large images for fast viewing (downloads remain original)
define('VIEW_MAX_DIMENSION',   2048);
define('THUMB_MAX_DIMENSION',  480);   // Grid drawer thumbnails
define('MAX_DECODE_PIXELS',    40000000); // Refuse to decode images above this pixel count (40 MP)
define('FFMPEG_PATH',          '');    // Absolute path to ffmpeg, or '' to try "ffmpeg" on PATH

// Supported image extensions (lowercase)
define('ALLOWED_EXTENSIONS',       ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif']);
// Supported video extensions (lowercase) — opened in the QuickTime-style player
define('ALLOWED_VIDEO_EXTENSIONS', ['mp4', 'm4v', 'mov', 'webm']);
```

---

## 4. Security Architecture (Highest Priority — Non-Negotiable)

Security is the primary design requirement. Every rule below must be implemented without shortcuts:

### 4.1 Authentication & Single-Account Enforcement

1. **Session Hardening (Before `session_start()`):**
* Set `session.use_strict_mode = 1`, `session.use_only_cookies = 1`, `cookie_httponly = true`, `cookie_samesite = 'Lax'`, and `cookie_secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')`.
* Enforce idle timeout: store `$_SESSION['last_activity'] = time()` and `$_SESSION['created_at'] = time()`. Destroy and force re-login if `time() - $_SESSION['last_activity'] > SESSION_TTL_SECONDS`.


2. **OAuth 2.0 Authorization Code Flow (Raw cURL):**
* **Step A (`?action=login`):** Generate `$_SESSION['oauth_state'] = bin2hex(random_bytes(32))`, a `nonce`, and a PKCE code verifier. Redirect to `https://accounts.google.com/o/oauth2/v2/auth` with:
* `client_id` = `GOOGLE_CLIENT_ID`
* `redirect_uri` = `GOOGLE_REDIRECT_URI`
* `response_type` = `code`
* `scope` = `openid email profile`
* `state` = `$_SESSION['oauth_state']`
* `prompt` = `select_account`
* `nonce` = the generated nonce
* `code_challenge` = SHA-256 of the code verifier (S256)
* `code_challenge_method` = `S256`


* **Step B (`?action=oauth_callback`):**
* Verify `state` using `hash_equals()`. Immediately `unset($_SESSION['oauth_state'])`. Reject with HTTP `403` on mismatch.
* Verify the transaction age against `OAUTH_TTL_SECONDS`.
* Exchange `$_GET['code']` via `POST` to `https://oauth2.googleapis.com/token` using `curl`, including the PKCE `code_verifier`.
* Validate the returned `id_token` by calling `https://oauth2.googleapis.com/tokeninfo?id_token=...` (or decoding + verifying via Google's userinfo endpoint `https://openidconnect.googleapis.com/v1/userinfo` with `Authorization: Bearer <access_token>`).
* Verify the `nonce` claim in the ID token matches the stored nonce using `hash_equals()`.


* **Step C (Strict Account Verification):**
* Verify `aud` matches `GOOGLE_CLIENT_ID` using `hash_equals()`.
* Verify `iss` is a Google issuer.
* Verify `exp` has not passed.
* Verify `email_verified === true` (boolean `true` or string `'true'`).
* Verify `strcasecmp(trim($userEmail), trim(ALLOWED_EMAIL)) === 0`.
* If `ALLOWED_GOOGLE_SUB !== ''`, verify `hash_equals(ALLOWED_GOOGLE_SUB, (string)$userSub)`.
* If **any** check fails: log the attempt via `error_log()`, do **not** create an authenticated session, and render a clean HTTP `403 Access Denied` page ("This Google account is not authorized to access this archive.").


* **Step D (Session Fixation Prevention):**
* On success, call `session_regenerate_id(true)` and store `$_SESSION['authenticated'] = true`, `$_SESSION['user_email']`, `$_SESSION['user_name']`, `$_SESSION['user_avatar']`, and `$_SESSION['user_sub']`.




3. **Default-Deny Gatekeeper:**
* Every route except `?action=login` and `?action=oauth_callback` **must** execute `requireAuth()` at the top of execution. Unauthenticated requests to the HTML UI render the Login Screen; unauthenticated requests to `?action=stream` or `?action=download` return `http_response_code(401); exit;`.


4. **Logout (`?action=logout`):**
* Must be triggered via `POST` with a valid CSRF token (`$_SESSION['csrf_token']`) to prevent logout-CSRF, clear `$_SESSION`, expire the session cookie, and redirect to `index.php`.



### 4.2 Path Traversal & Filesystem Isolation

Implement a single canonical path resolution function `resolveSafePath(string $relativePath, bool $expectDir): ?string`:

1. Reject any `$relativePath` containing null bytes (`\0`).
2. Normalize slashes (`str_replace('\\', '/', $relativePath)`), trim leading/trailing `/`.
3. Reject any path segment equal to `.` or `..`, or starting with `.` (blocks hidden files/folders like `.git`, `.DS_Store`, `.htaccess`).
4. Ensure `PHOTOS_BASE_DIR !== ''` and `is_dir(PHOTOS_BASE_DIR)`.
5. Construct target path: `$candidate = $relativePath === '' ? PHOTOS_BASE_DIR : PHOTOS_BASE_DIR . DIRECTORY_SEPARATOR . $relativePath`.
6. Resolve canonical filesystem path: `$real = realpath($candidate)`. Return `null` if `$real === false`.
7. **Strict Jail Check:** Verify that `$real === PHOTOS_BASE_DIR` OR `str_starts_with($real, PHOTOS_BASE_DIR . DIRECTORY_SEPARATOR)`. (This guarantees symlink escapes pointing outside `files/` are completely blocked.)
8. If `$expectDir === true`, verify `is_dir($real)`. If `$expectDir === false`, verify `is_file($real)` and that `strtolower(pathinfo($real, PATHINFO_EXTENSION))` is in the combined allow-list (`ALLOWED_EXTENSIONS` + `ALLOWED_VIDEO_EXTENSIONS`).

### 4.3 Secure Binary Streaming & Download Endpoints

1. **MIME Validation:** Use `finfo_open(FILEINFO_MIME_TYPE)` on the resolved file. Only allow `image/jpeg`, `image/png`, `image/gif`, `image/webp`, `image/avif`, `video/mp4`, `video/x-m4v`, `video/quicktime`, `video/webm`. Never trust file extensions alone.
2. **Headers on `?action=stream`:**
* `Content-Type: <verified_mime>`
* `X-Content-Type-Options: nosniff`
* `Cache-Control: private, max-age=86400`
* `ETag: "<sha256_of_path_and_mtime>"` (return `304 Not Modified` if `HTTP_IF_NONE_MATCH` matches so sliding back and forth is instantaneous).
* `Content-Disposition: inline; filename="<sanitized_basename>"`


3. **Headers on `?action=download`:**
* Always stream the **unmodified original file** (never the resized cache).
* `Content-Type: <verified_mime>`
* `X-Content-Type-Options: nosniff`
* `Content-Disposition: attachment; filename="<sanitized_basename>"; filename*=UTF-8''<rawurlencode_basename>`
* `Content-Length: <filesize>`
* Clean all output buffers (`while (ob_get_level()) ob_end_clean();`) before calling `readfile($realPath)`.



### 4.4 HTTP Security Headers (Sent on All HTML Responses)

```php
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-...' https://squidjam.github.io; style-src 'self' 'unsafe-inline' https://squidjam.github.io; img-src 'self' data: blob: https://lh3.googleusercontent.com; media-src 'self'; connect-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self';");

Note: the `script-src` directive uses a per-response CSP nonce (not `'unsafe-inline'`), generated with `random_bytes(18)`. The nonce is embedded in every `<script>` tag via the `nonce` attribute.

```

---

## 5. `squidjam/FlexSlider` Integration & Viewport Fitting

### 5.1 Loading `<flex-slider>`

* Include the dependency-free `<flex-slider>` Web Component from `https://squidjam.github.io/FlexSlider/` (e.g., `<script type="module" src="https://squidjam.github.io/FlexSlider/flex-slider.js"></script>`).
* Render each image in the current directory inside `<flex-slider id="photoSlider">`:
```html
<flex-slider id="photoSlider" aria-label="Folder Image Viewer">
  <img
    src="index.php?action=stream&amp;path=..."
    alt="IMG_001.jpg"
    loading="lazy"
    decoding="async"
    data-index="0"
    data-filename="IMG_001.jpg"
    data-dimensions="4032 × 3024"
    data-filesize="4.2 MB"
    data-modified="2025-10-14 16:22"
    data-download-url="index.php?action=download&amp;path=..."
  >
  <!-- Video files use action=poster instead of action=stream for the src -->
  <img
    src="index.php?action=poster&amp;path=..."
    alt="clip.mp4"
    loading="lazy"
    decoding="async"
    data-index="1"
    data-filename="clip.mp4"
    data-dimensions="1920 × 1080"
    data-filesize="12.5 MB"
    data-modified="2025-10-15 09:00"
    data-download-url="index.php?action=download&amp;path=..."
  >
  <!-- Repeat for all images in current folder, naturally sorted (strnatcasecmp) -->
</flex-slider>

```


* **Progressive Fallback:** Include lightweight vanilla JS carousel/scroll-snap enhancements and CSS so that even if external CDN access to `squidjam.github.io` is ever offline or blocked, `<flex-slider>` still behaves as a smooth, horizontal snap-scrolling, swipeable, arrow-navigable full-viewport slider with zero broken UI.

### 5.2 Strict Viewport Fitting CSS (Desktop, Phone Portrait & Phone Landscape)

Images must **never** overflow the viewport vertically or horizontally, regardless of whether a photo is `9:16` vertical or `21:9` panoramic, and regardless of phone orientation:

```css
:root {
  --topbar-h: 56px;
  --folderbar-h: 52px; /* Collapses to 0px when current folder has no subfolders */
}

html, body {
  margin: 0;
  padding: 0;
  height: 100dvh;
  width: 100vw;
  overflow: hidden;
  background: #0b0d10;
  color: #f1f5f9;
  font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
}

.viewer-stage {
  position: relative;
  width: 100%;
  height: calc(100dvh - var(--topbar-h) - var(--folderbar-h));
  display: flex;
  align-items: center;
  justify-content: center;
  background: #07080a;
  overflow: hidden;
}

flex-slider {
  display: flex;
  width: 100%;
  height: 100%;
  max-width: 100%;
  max-height: 100%;
}

flex-slider img {
  width: 100%;
  height: 100%;
  max-width: 100%;
  max-height: calc(100dvh - var(--topbar-h) - var(--folderbar-h));
  object-fit: contain; /* Guarantees entire image fits viewport without cropping or scrollbars */
  user-select: none;
  -webkit-user-drag: none;
}

```

* **Phone Landscape Optimization (`@media (max-height: 500px) and (orientation: landscape)`):**
* Compact `--topbar-h` to `44px` and `--folderbar-h` to `40px` so maximum vertical screen real estate is preserved for the photograph.



### 5.3 Active Slide Synchronization with Topbar

Attach a synchronization controller in vanilla JS that listens to the `slide-end` event from `<flex-slider>` (which carries `{ index, slide, count }`) so whenever the active image changes:

1. Updates the topbar **Filename**, **Counter** (`3 / 24`), **Resolution** (`4032 × 3024`), **File Size** (`4.2 MB`), and **Modified Date**.
2. Updates the topbar **Download** button `href` to point to `data-download-url` of the currently visible image.
3. Updates `window.history.replaceState` with `#slide=<index>` so refreshing the page restores the exact photo the user was viewing.
4. Supports clicking any thumbnail in the optional filmstrip/grid drawer (`G` key or grid icon) to jump straight to that slide.


---

## 6. User Interface & UX Specification

### 6.1 Visual Aesthetic

* **Theme:** Sleek dark-room photography viewer (`#0b0d10` primary surface, `#13171d` elevated bars, `rgba(255, 255, 255, 0.08)` hairline borders, `#38bdf8` subtle sky-blue accent).
* **Zero Clutter:** No heavy drop shadows, no bright white backgrounds that ruin photo contrast.

### 6.2 Topbar Component (Fixed/Sticky Top, `56px` height)

Arranged left-to-right with responsive collapsing on narrow mobile screens:

1. **Left Group (Navigation):**
* **Home / Root Button** (`/` icon) — jumps to `PHOTOS_BASE_DIR`.
* **Parent Folder Button (`..` / Up Arrow)** — navigates to parent directory (`?dir=<parent>`). Visually disabled (`opacity: 0.35; pointer-events: none`) when already at root.
* **Interactive Breadcrumbs:** `Root / 2025-Trips / Barcelona` (on screens `< 640px`, truncates intermediate segments with `…` while keeping Root and Current Folder clickable).


2. **Center Group (Active Photo Details):**
* Active filename (truncated with `text-overflow: ellipsis`, full name in `title` tooltip).
* Metadata badge: `3 / 24 • 4032×3024 • 4.2 MB` (on narrow mobile portrait `< 480px`, shows `3 / 24` prominently and places dimensions/size in a clean `ⓘ` info popover so the topbar never wraps onto two lines).


3. **Right Group (Actions):**
* **Grid / Filmstrip Toggle Button (`G`):** Opens a slide-over thumbnail grid drawer of the current folder's images for rapid jumping.
* **Download Button (`D`):** High-contrast primary pill button with download icon (`Download` label on desktop, icon-only on `< 480px`) linking to `?action=download&path=<current_image>`.
* **Logout Form Button:** Compact icon button submitting a `POST` request with CSRF token to `?action=logout`.



### 6.3 Subfolder Navigation Bar (`52px` height when subfolders exist)

* Directly beneath the topbar, render a horizontal, touch-scrollable ribbon of subfolder chips/cards for all immediate subdirectories of the current folder (sorted naturally with `strnatcasecmp`):
* Each chip displays a folder icon, folder name, and subtle badge showing count of subfolders/photos inside (e.g., `📁 Barcelona (18)`).
* Clicking a folder navigates to `?dir=<encoded_relative_path>`.


* If the current folder contains **no subfolders**, hide this bar automatically (`--folderbar-h: 0px`) to maximize image viewing height.

### 6.4 Empty Folder & Error States

* **Folder has subfolders, 0 images:** Display a centered, tasteful empty-state panel in the stage area showing clickable subfolder cards ("This folder contains 4 subfolders — select one to browse photos").
* **Folder is completely empty:** Display a clean "No photos or folders here" state with a prominent **Back to Parent Folder** button.

### 6.5 Keyboard Shortcuts (Desktop)

* `ArrowRight` / `ArrowLeft`: Next / Previous image in `<flex-slider>`.
* `Backspace` or `Alt + ArrowUp`: Navigate to Parent Folder.
* `d` / `D`: Trigger download of current image.
* `g` / `G`: Toggle thumbnail grid drawer.
* `Escape`: Close thumbnail grid drawer or info popover.


---

## 7. Single-File Internal Router (`index.php`)

Structure `index.php` in this exact top-to-bottom execution order:

1. `declare(strict_types=1);` & **Configuration Constants**.
2. **Security Headers & Session Initialization** (with `SameSite=Lax`, `HttpOnly`, `Secure`, idle timeout check).
3. **Helper Functions:**
* `resolveSafePath(string $rel, bool $expectDir): ?string`
* `detectMime(string $realPath): ?string` (uses `finfo` with per-extension MIME allow-list; fails closed if `fileinfo` extension is missing)
* `scanDirectoryContents(string $realDir, string $relDir): array` (returns naturally sorted `folders` and `images` arrays with metadata).
* `getOrCreateViewResizedImage(string $realPath, string $mime): string` (uses `ext-gd` + EXIF orientation auto-rotation if available, cached in `sys_get_temp_dir()`, falls back to `$realPath`).
* `getOrCreateVideoPoster(string $realPath): string` (uses ffmpeg if available, cached in `sys_get_temp_dir()`)
* `sendFile(string $real, string $mime, string $rel, string $disposition): never` (handles ETag, byte ranges, Content-Disposition)
* `httpJson(string $endpoint, ?array $postFields): array` (cURL JSON helper for OAuth token exchange and ID token validation)
* `formatBytes(int $bytes): string`
* `e(string $val): string` (`htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`)
* `url(array $query = []): string` (builds RFC 3986 query strings)


4. **Action Router (`$_GET['action'] ?? 'browse'`):**
* `login`: Redirects to Google OAuth URL.
* `oauth_callback`: Exchanges code, verifies `state`, verifies `ALLOWED_EMAIL` & `email_verified`, regenerates session, redirects to `index.php`.
* `logout`: Verifies `POST` + CSRF token, destroys session, redirects to `index.php`.
* `stream`: Calls `requireAuth()`, resolves file via `resolveSafePath(..., false)`, verifies MIME via `finfo`, checks `ETag`, streams viewport-optimised image or video inline. Supports byte ranges for video seeking.
* `download`: Calls `requireAuth()`, resolves file via `resolveSafePath(..., false)`, verifies MIME via `finfo`, streams original file with `Content-Disposition: attachment`. Never resized, never ranged.
* `poster`: Calls `requireAuth()`, resolves a video file, generates or serves a cached JPEG poster frame (via ffmpeg or client-side fallback).
* `browse` (default): If not authenticated, renders the **Login View** (dark card with "Sign in with Google" button) and exits. Otherwise, resolves `$_GET['dir'] ?? ''` via `resolveSafePath(..., true)` (falling back to root or `404` if invalid), scans directory contents, and renders the **Explorer & FlexSlider HTML View**.


---

## 8. Comprehensive Engineering Prompt: QuickTime Player UI Aesthetic & Functionality for Web

### Objective

Implement a fully custom, cinematic web-based video player overlay that replicates the classic, elegant aesthetic and behavior of Apple's desktop QuickTime Player. The component must integrate seamlessly into a flex-viewer interface, mounting as a responsive modal overlay when a media thumbnail or link is activated.

---

### A. Component Architecture & State Management

The player should be built as a modular UI component wrapping a native HTML5 `<video>` element.

#### Core State Variables Required:

* **`isPlaying`** (boolean): Tracks playback state (`true` for playing, `false` for paused).
* **`currentTime`** (number): Current playback time in seconds.
* **`duration`** (number): Total media duration in seconds.
* **`buffered`** (number): Percentage or time value representing loaded buffer data.
* **`volume`** (number): Current volume level from `0.0` to `1.0`.
* **`isMuted`** (boolean): Tracks audio mute state.
* **`isFullscreen`** (boolean): Tracks browser fullscreen mode.
* **`isPiPActive`** (boolean): Tracks Picture-in-Picture mode state.
* **`isControlsVisible`** (boolean): Controls opacity/visibility of the control bar based on cursor hover and inactivity timeouts.

---

### B. Visual Style & Layout Specifications

To capture the authentic QuickTime macOS aesthetic, adhere strictly to these CSS design tokens:

* **Player Modal Container (`.quicktime-modal`)**:
* Position: Fixed or absolute overlay covering the viewport or flex-viewer container (`inset: 0;`).
* Background: Deep neutral dark overlay (`rgba(0, 0, 0, 0.85)`) for cinematic focus.


* **Video Element (`video`)**:
* Width/Height: `100%`, object-fit: `contain`.


* **Control Bar Container (`.quicktime-controls`)**:
* Position: Absolute overlay positioned at the bottom of the video container (`bottom: 16px; left: 16px; right: 16px;`).
* Background Styling: Semi-translucent dark charcoal (`rgba(30, 30, 30, 0.75)`).
* Effects: Backdrop blur (`backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px);`), border-radius (`8px`), and a subtle drop shadow (`box-shadow: 0 8px 32px rgba(0, 0, 0, 0.4)`).
* Padding: `10px 16px`.
* Typography: Clean, anti-aliased sans-serif for labels, and monospaced font (`font-variant-numeric: tabular-nums;`) for time readouts to prevent layout jitter.


---

### C. Interaction & Behavior Patterns

#### Hover-Activated Controls & Inactivity Auto-Hide

* **Hover Trigger**: The control bar defaults to `opacity: 0` and `pointer-events: none` during playback. When the user moves the cursor over the video container (`mouseenter`), transition to `opacity: 1` and `pointer-events: auto` using a smooth cubic-bezier transition (`transition: opacity 0.3s ease;`).
* **Inactivity Timeout**: Implement a `setTimeout` (e.g., `2500ms`) whenever the mouse stops moving over the player. If no cursor movement or control interaction occurs, fade the controls back out.
* **Pause State Override**: If the video is paused (`isPlaying === false`), the control bar must remain permanently visible regardless of cursor position.

---

### D. Control Bar Elements & Functional Requirements

Arrange elements in a clean, single-row flex layout (`align-items: center; justify-content: space-between; gap: 12px;`):

1. **Play / Pause Toggle Button**:
* Crisp vector icon (SVG) switching between a Play triangle and a Pause dual-bar.
* Triggers `video.play()` or `video.pause()`.


2. **Elapsed Time Readout**:
* Monospaced text displaying current time formatted as `MM:SS` or `HH:MM:SS` (derived from `video.currentTime`).


3. **Interactive Scrubber (Seek Bar)**:
* A custom-styled range input (`<input type="range">`) or custom DOM track featuring:
* A background track representing total duration.
* A secondary progress bar underneath tracking buffered ranges (`video.buffered`).
* A primary progress bar tracking elapsed time.
* A custom thumb handle that scales slightly on hover.


* *Behavior*: Scrubbing or clicking updates `video.currentTime` smoothly. Support both mouse and touch drag events.


4. **Remaining Time Readout**:
* Monospaced text displaying negative remaining time (e.g., `-02:15`), calculated as `video.currentTime - video.duration`.


5. **Secondary Action Group (Right-Aligned)**:
* **Volume / Mute Control**: Icon button toggling mute state, paired with a compact horizontal slide-out volume slider (`0.0` to `1.0`).
* **Picture-in-Picture (PiP) Toggle**: Leverages the browser's native `document.pictureInPictureEnabled` and `video.requestPictureInPicture()`. Hide or disable gracefully if unsupported.
* **Direct Download Button**: A button linking directly to the media source asset utilizing the HTML5 `download` attribute (`<a href="..." download>`) to trigger instant file saving.
* **Fullscreen Toggle**: Triggers the Fullscreen API (`element.requestFullscreen()` / `document.exitFullscreen()`), toggling the container between standard view and full viewport coverage.



---

### E. Integration Workflow within the Flex-Viewer

1. **Trigger Event**: User clicks a thumbnail, preview card, or media link inside the flex-viewer.
2. **DOM Mounting**: The application dynamically mounts the `<quicktime-modal>` layer into the DOM tree, passing the selected media URL (`src`) and metadata.
3. **Event Binding**: Programmatically bind all HTML5 video events (`timeupdate`, `loadedmetadata`, `progress`, `ended`, `play`, `pause`) to update the component's internal state variables in real-time.
4. **Cleanup & Dismissal**: Pressing `Escape` or clicking a dedicated close (`X`) button unmounts the modal, pauses the video stream, and cleans up all event listeners to prevent memory leaks.


---

## 9. Pre-Delivery Verification Checklist for the Implementing Model

Before outputting the final `index.php`, verify every item below:

* [ ] Is the entire application self-contained in a single `index.php` file with zero Composer or external PHP dependencies?
* [ ] Does `resolveSafePath()` block `../..`, encoded `%2e%2e%2f`, null bytes, dotfiles (`.env`, `.git`), and symlinks escaping `PHOTOS_BASE_DIR`?
* [ ] Does OAuth reject any Google account whose verified email does not match `ALLOWED_EMAIL` with HTTP `403`?
* [ ] Are session cookies configured with `SameSite=Lax`, `HttpOnly=true`, and `session_regenerate_id(true)` upon login?
* [ ] Does `?action=download` always serve the full-resolution original file with `Content-Disposition: attachment`?
* [ ] Does `<flex-slider>` use the Web Component markup (`<flex-slider><img ...></flex-slider>`) rather than jQuery `.flexslider()`?
* [ ] Do images fit `100%` within `calc(100dvh - topbar - folderbar)` via `object-fit: contain` on desktop, phone portrait, and phone landscape with zero page scrollbars?
* [ ] Does the topbar dynamically update filename, `index / total`, dimensions, file size, and download URL whenever the active slide changes?
* [ ] Does the video files show a thumbnail of the video in the flex slider?
* [ ] Does clicking on the video thumbnail trigger the quicktime-like video viewer with full UI and controls?

