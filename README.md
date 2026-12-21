# squiddy-viewer

A lightweight, authenticated photo and video viewer for a personal photo archive.

The application logic lives in one PHP entry point, with a separate stylesheet and private
external configuration. There is no Composer, framework, or database. Run the PHP build script to
create a `dist/` package with both Apache protection files and an empty `htdocs/files/` folder.
Point it at a photo archive outside the public web root when possible; an Apache-protected folder
inside the web root is available for hosts that require it. The viewer provides a folder-first grid
of subfolders and media, a switchable full-viewport slider, a filmstrip drawer, byte-exact original
downloads, Google sign-in restricted to one
account, and a QuickTime-style overlay player for video.

---

## Table of contents

1. [What it does](#1-what-it-does)
2. [Screens and interactions](#2-screens-and-interactions)
3. [Architecture](#3-architecture)
4. [Directory layout and deployment](#4-directory-layout-and-deployment)
5. [Configuration reference](#5-configuration-reference)
6. [Routing reference](#6-routing-reference)
7. [Security model](#7-security-model)
8. [Google OAuth setup](#8-google-oauth-setup)
9. [Images: streaming, resizing and downloads](#9-images-streaming-resizing-and-downloads)
10. [Video: posters, seeking and the player](#10-video-posters-seeking-and-the-player)
11. [The flex-slider integration](#11-the-flex-slider-integration)
12. [Rendering and viewport rules](#12-rendering-and-viewport-rules)
13. [View controls](#13-view-controls)
14. [Keyboard shortcuts](#14-keyboard-shortcuts)
15. [Caching and the temp directory](#15-caching-and-the-temp-directory)
16. [Tests](#16-tests)
17. [Deploying to shared hosting](#17-deploying-to-shared-hosting)
18. [Troubleshooting](#18-troubleshooting)
19. [Operational checklist](#19-operational-checklist)
20. [Repository layout](#20-repository-layout)
21. [Licence and credits](#21-licence-and-credits)

---

## 1. What it does

**Version:** 0.4.0

| Capability | Detail |
| --- | --- |
| Browse folders | Folder-first grid of subfolders and media; naturally sorted (`photo2` before `photo10`), hidden files and dot-directories excluded |
| View photos | Full-viewport slider, `object-fit: contain`, no cropping, no page scrollbars |
| View video | Poster frame in the slider, click to open a QuickTime-style overlay with full controls |
| Download | Always the untouched, full-resolution original — never a resized copy |
| Preview fast | A viewport-sized cache (max 2048 px, quality 85) is generated on demand when GD is present |
| Authenticate | Google OAuth 2.0 authorization code flow with PKCE, restricted to one email address |
| Stay private | Every byte, including image downloads, is routed through the PHP file and checked against the session |
| Slideshow | Auto-advance through photos with configurable speed (1–30 seconds per slide) |
| Fit modes | Switch between Contain (full image visible), Cover (fill viewport, may crop) and Fill (stretch to fill) |
| Rotate | Rotate the current image 90° clockwise, with an optional lock to preserve orientation across slides |
| Thumbnail drawer | Search, filter by type (images/videos), sort by name/date/size, and adjust thumbnail size |

Deploy `index.php` and `styles.css` together. Keep the private `config.php` and, when possible,
the media archive outside the public web root. For hosts that only provide public storage, use the
Apache-protected `files/` fallback described below and verify its direct-access denial.

---

## 2. Screens and interactions

### 2.1 Login screen

A centred dark card with a Google sign-in button. Shown for any request that is not
authenticated and not a binary asset route. If the external `config.php` still contains
placeholder values, the card additionally shows a "Setup required" note, and `?action=login`
refuses with HTTP 500 rather than sending you to Google with a fake client ID. A missing or
invalid config file fails closed with a generic HTTP 500 response.

### 2.2 Message screen

Used for every non-recoverable state: 400 (HTTP refused), 403 (account not authorized),
404 (folder or file not found), 405 (wrong method), 415 (unsupported media type), 500 (not
configured, photo directory missing), 502 (Google unreachable). Each shows the status code, a
plain-language explanation and, where one makes sense, a single button back to a safe place.

### 2.3 Explorer

The explorer opens in **folder view**. Use the topbar view switch to move between the folder contents and the **slider view**.

**Topbar — 56 px (44 px in phone landscape).** Left to right:

- Home button (`/`) — jumps to the archive root.
- Parent button (`..`) — disabled at the root (`opacity: 0.35; pointer-events: none`).
- Breadcrumbs — truncated with an ellipsis on narrow screens, with Root and the current folder
  always remaining clickable.
- Centre — current folder and item counts in folder view; active filename (ellipsised, full name
  in `title`) and metadata such as `3 / 24 • 4032×3024 • 4.2 MB` in slider view. Below 480 px
  the slider details collapse into a `ⓘ` popover so the bar never wraps.
- Right — folder/slider view switch, thumbnail drawer button (`G`), a high-contrast Download
  pill, and the logout button. Below
  480 px the Download label drops to icon-only.

**Folder view (default).** A scrollable responsive grid shows subfolders and thumbnail cards for
the current folder's images and videos. Selecting a folder opens it; selecting a media card opens
that item in the slider.

**Subfolder ribbon — 52 px (40 px in phone landscape).** Visible in slider view as a horizontally scrollable row of
folder chips, each showing a folder icon, the name and a count of visible entries inside. When
the current folder has no subfolders the whole bar collapses to zero height so the photograph
gets those pixels back.

**Slider view.** The slider fills `calc(100dvh - topbar - folderbar)` with the current folder's
photos and videos. The view switch returns to the folder grid without changing the current folder.

### 2.4 Thumbnail drawer

A slide-over panel of square thumbnails for the current folder, opened with `G` or the grid
button. The active thumbnail is outlined in the accent colour. Clicking a thumbnail jumps the
slider to it; closing the drawer returns focus to the grid button. Video thumbnails carry a
small play glyph.

**Toolbar controls.** The drawer toolbar provides powerful browsing aids:

- **Search** — type to filter thumbnails by filename in real time. A "No matching files" message
  appears when nothing matches.
- **Sort** — sort thumbnails by Name (natural sort), Date (modified, newest first), Size
  (largest first) or Type (images before videos).
- **Type filter** — show All files, only Images, or only Videos. The active filter is
  highlighted.
- **Thumbnail size** — three sizes: Small (4-column grid), Medium (3-column grid, default)
  and Large (2-column grid). The active size is highlighted.
- **Count badge** — shows the number of visible thumbnails after filtering.

### 2.5 Empty states

- **Subfolders but no images** — a centred panel of clickable folder cards.
- **Completely empty** — "No photos or folders here" with a prominent Back to Parent button.

### 2.6 Video player

A modal overlay that copies the desktop QuickTime Player aesthetic: a cinematic dark scrim, a
translucent blurred control bar (`rgba(30, 30, 30, 0.75)`, `backdrop-filter: blur(12px)`,
8 px radius, soft drop shadow) and monospaced, tabular time readouts so the numbers do not
jitter as they count.

---

## 3. Architecture

A single request walks through this pipeline:

```text
HTTP request
  │
  ├─ 1. Configuration constants            (defined at the top of the file)
  ├─ 2. Security headers + CSP nonce       (random_bytes, per response)
  ├─ 3. HTTPS check                       (400 before any session exists)
  ├─ 4. Session bootstrap                 (strict mode, Lax, HttpOnly, idle + absolute TTL)
  ├─ 5. Action router                     ($_GET['action'], default "browse")
  │      ├─ login / oauth_callback        public
  │      ├─ logout                        POST + CSRF, authenticated
  │      ├─ stream / download / poster    authenticated, binary
  │      └─ browse                        authenticated, HTML
  ├─ 6. Helper layer
  │      resolveSafePath()  detectMime()  scanDirectoryContents()
  │      getOrCreateViewResizedImage()    getOrCreateVideoPoster()
  │      sendFile()         httpJson()    e()  formatBytes()  url()
  └─ 7. View renderers                    renderHead() renderExplorerView() …
```

The file is organised in numbered sections so the flow above is readable top to bottom:

| Area | Contents |
| --- | --- |
| Startup | Loads and validates private `config.php`, then applies security headers, HTTPS guard and session initialisation |
| Helpers | Path resolution, media handling, OAuth verification, response helpers |
| Router | Dispatches browse, OAuth, logout and authenticated media actions |
| Views | Login, message and explorer renderers |

### 3.1 Design decisions worth knowing

**One PHP entry point, deliberately.** There is no Composer, autoloader or `vendor/` directory.
The application logic is in `index.php`; `styles.css` is a separate static asset, and private
settings are loaded from `config.php` outside the public web root. The repository's
`config.example.php` is a safe template, not the live config. Helpers are functions and views are
renderers rather than classes — chosen for legibility in a single scroll, not for testability of
the PHP itself (see [Tests](#16-tests)).

**Recommended: keep photos outside the web root.** The archive is then not addressable by the web
server at all, and images are reachable only through authenticated `index.php` endpoints. If a
shared host requires the archive under `htdocs/files/`, the package includes an Apache `.htaccess`
there to deny direct requests; use that fallback only after verifying the host enforces it.

**The asset divergence is real and intentional.** Because of the point above, there is no
`<img src="../files/pic.jpg">` anywhere. Every image is
`index.php?action=stream&path=…` and every download is
`index.php?action=download&path=…`.

**No client library.** No jQuery, no slider plugin, no icon font, no CSS framework. Icons are
inline SVG, the slider is a web component, the video player is a custom element.

---

## 4. Directory layout and deployment

### 4.1 Package and installed layout

```text
dist/
├── config.example.php         # safe template only; copy to private config.php
└── htdocs/                    # upload as the web server DocumentRoot
    ├── .htaccess              # directory listing and hidden-file protections
    ├── index.php
    ├── styles.css
    └── files/                 # empty archive location; optional Apache-protected fallback
        └── .htaccess          # denies direct HTTP access to this folder and its contents
```

The recommended installed host layout is:

```text
site-root/                     # outside the public web root
├── config.php                 # private settings; never commit or serve
├── private-photos/            # archive; never served as static files
└── htdocs/                    # DocumentRoot
    ├── .htaccess
    ├── index.php
    ├── styles.css
    └── files/
        └── .htaccess
```

By default, the app loads `config.php` from the directory immediately above the one containing
`index.php` (beside `htdocs/`). Set `PHOTOS_BASE_DIR` in that config to the archive's absolute
filesystem path; it can point anywhere PHP is allowed to read. For example, with `config.php`
beside `htdocs/`, use `realpath(__DIR__ . '/private-photos') ?: ''` for the recommended private
archive. If you must store photos under the document root, use
`realpath(__DIR__ . '/htdocs/files') ?: ''` and follow the Apache requirements in the next section.
If the host keeps config in a different private location, set the server-side
`SQUIDDY_VIEWER_CONFIG` environment variable to its absolute path. Never derive that setting from
a request parameter.

### 4.2 Web server configuration

Set the DocumentRoot to the package's `htdocs/` directory, not the directory containing the
private archive. The private archive is served only through authenticated PHP endpoints. If you
cannot keep it outside the web root, store it in `htdocs/files/`, upload both packaged `.htaccess`
files, and verify a direct media URL returns `403` while the authenticated viewer still works.
Apache must allow the required overrides (`Options`, `Indexes`, `FileInfo`, and `AuthConfig`); `.htaccess` is
ignored by Nginx and other servers unless they are configured separately. The `files/.htaccess`
rule is inherited by nested folders, so do not add deeper `.htaccess` files that override it.

**Nginx:**

```nginx
server {
    listen 443 ssl http2;
    server_name photos.example.com;

    root /srv/photos/htdocs;
    index index.php;
    autoindex off;

    # Required if the archive is stored inside the public document root.
    location ^~ /files/ { deny all; }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTPS on;            # required: the app refuses plain HTTP
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }

    client_max_body_size 1m;               # nothing is uploaded; keep it small
}

server {
    listen 80;
    server_name photos.example.com;
    return 301 https://$host$request_uri;
}
```

**Apache:** the package provides `htdocs/.htaccess` and `htdocs/files/.htaccess`. Keep the first
beside `index.php`; keep the second inside the `files/` directory. Enable overrides for the
document root so Apache reads both files:

```apache
<VirtualHost *:443>
    ServerName photos.example.com
    DocumentRoot /srv/photos/htdocs
    SSLEngine on
    SSLCertificateFile      /etc/letsencrypt/live/photos.example.com/fullchain.pem
    SSLCertificateKeyFile   /etc/letsencrypt/live/photos.example.com/privkey.pem

    <Directory /srv/photos/htdocs>
        AllowOverride All
        Require all granted
    </Directory>

    # Optional defence in depth when the archive is stored outside htdocs/.
    <Directory /srv/photos/files>
        Require all denied
    </Directory>
</VirtualHost>
```

Nginx ignores `.htaccess`; use a server-level `location ^~ /files/ { deny all; }` rule when the
archive is under the document root. For any server, test a direct media URL before placing personal
files there.

### 4.3 PHP requirements

| Requirement | Detail |
| --- | --- |
| PHP | 8.1 or newer (`never` return types, `str_contains`, `match`, `??=`) |
| Required extensions | `curl`, `fileinfo`, `json`, `session` |
| Optional extensions | `gd` (viewport resizing), `exif` (JPEG auto-rotation), `posix` (cache ownership check) |
| Optional binary | `ffmpeg` (server-side video poster frames) |
| HTTPS | Mandatory. The application returns HTTP 400 for plain HTTP unless the localhost escape hatch is enabled |

Check your host with:

```bash
php -v
php -m | grep -E 'curl|fileinfo|json|session|gd|exif'
php -l index.php
```

### 4.4 Build and install

```bash
# 1. From the repository root, generate the distributable package
php build.php
php -l dist/htdocs/index.php

# 2. On the host, create a private config/media location and public web root
mkdir -p /srv/squiddy-viewer/htdocs /srv/squiddy-viewer/private-photos
# Copy the entire htdocs tree, including hidden .htaccess files and the files/ directory.
cp -R dist/htdocs/. /srv/squiddy-viewer/htdocs/
cp dist/config.example.php /srv/squiddy-viewer/config.php

# 3. Copy the archive to the private location; grant the PHP process read access
cp -R /path/to/your/photo-archive/. /srv/squiddy-viewer/private-photos/

# 4. Edit config.php: OAuth values, allowed account, and the absolute media path
php -l /srv/squiddy-viewer/htdocs/index.php
```

Set the host's DocumentRoot to `/srv/squiddy-viewer/htdocs`, terminate HTTPS at a trusted web
server/proxy, and open `https://your-domain/` to sign in. Use permissions that let the PHP process
read `config.php` and the archive without making either readable by unrelated users. Configure
`PHOTOS_BASE_DIR` as `/srv/squiddy-viewer/private-photos` (or the archive's actual absolute path).
Do not upload photos under `htdocs/` unless you must use the Apache-protected fallback described
below. When using a file manager or FTP client, enable display and upload of hidden files so both
`.htaccess` files are transferred.

### 4.5 Distributable package layout and configuration

The default build copies the core application inputs into this structure. Run `php build.php` from
the repository root whenever you want a fresh package:

```text
dist/
├── config.example.php       # safe template; placeholders only
└── htdocs/                  # upload this directory as the site's document root
    ├── .htaccess            # in the document root, beside index.php
    ├── index.php
    ├── styles.css
    └── files/               # created by the build; no photo archive is bundled
        └── .htaccess        # inside files/, denies direct browser access
```

The recommended choice is a real photo archive outside `htdocs/`, in a separate path readable by
PHP. The generated `htdocs/files/` directory is empty except for its protection file; it exists
for the alternate shared-hosting layout below and does not contain any personal media by default.
The `files/.htaccess` rule prevents direct HTTP access only when Apache honors `.htaccess` and the
host permits the required overrides. This is weaker than keeping the archive outside the web root.
A secure host layout would look like:

```text
site-root/                    # not publicly served
├── config.php                # private settings; never commit or expose
├── files/                    # private archive; never served as static files
└── htdocs/                   # the web server's document root
    ├── .htaccess
    ├── index.php
    ├── styles.css
    └── files/
        └── .htaccess
```

If the host only provides storage under the public directory, you may instead place the archive in
`htdocs/files/`. Set `PHOTOS_BASE_DIR` in the private config to its absolute filesystem path, for
example `/home/yourusername/public_html/files`. Upload the two files at exactly these paths:
`public_html/.htaccess` (beside `index.php`) and `public_html/files/.htaccess` (inside the archive
folder). Apache applies the nested rule to its subfolders; do not copy it into every folder. Make
sure your FTP client shows/uploads dotfiles, then test a direct photo URL and confirm it returns
`403` before placing your archive there. PHP can still read and stream the files through the app.

The generated `config.example.php` contains placeholders, not credentials. Copy it to
`config.php` beside `htdocs/` and configure the OAuth client, allowed Google account, and
`PHOTOS_BASE_DIR`. Keep the actual `config.php` outside the public web root and out of version
control. The app verifies that the file is readable, defines every required setting, and points
to a readable media directory; it returns a generic HTTP 500 and logs a server-side message if
the config is missing or invalid.

`build.php` does not include photos, secrets, the ignored local `deploy/` directory, or tests. The
default build copies the core app only; the optional theme package has its own explicit build mode
described below. It copies the tracked Apache templates from `packaging/`, and overwrites generated
files when run again, while leaving other files in `dist/` (including a private `config.php` and any
archive) untouched. `/dist/` is Git-ignored.
If the private config lives somewhere other than beside `htdocs/`, configure the trusted PHP/web
server environment variable `SQUIDDY_VIEWER_CONFIG` with its absolute path.

### 4.6 Optional themes add-on

The normal viewer package has only the built-in Classic appearance and dark/light mode. Theme
presets are a separate add-on and are not copied by `php build.php`. To install them, build and
upload the optional package:

```bash
php build.php --themes-addon
# Upload dist/themes-addon/htdocs/addons/themes/ to the matching path under your web root.
```

Then set `ENABLE_THEME_ADDON` to `true` in the private `config.php`. The picker and requests for
the add-on assets appear only when that setting is enabled and both files are present and readable.
The selection is saved in browser `localStorage`. To uninstall, set the flag to `false` and delete
the public `addons/themes/` directory; if the flag is true but an asset is missing, the viewer falls
back to Classic without requesting it. The optional styles and script are public static files and
contain no secrets.

---

## 5. Configuration reference

Deployment settings are defined in a private `config.php`, copied from `config.example.php` and
loaded by `index.php` before the application starts. Keep the example's placeholders out of
production and never place the real config in the public web root. See
[Build and install](#44-build-and-install) for package and hosting steps.

### 5.1 Version

| Constant | Default | Meaning |
| --- | --- | --- |
| `VIEWER_VERSION` | `'0.4.0'` | Application version for deployment tracking. Displayed in the README and used for release tagging. |

### 5.2 Sign-in

| Constant | Default | Meaning |
| --- | --- | --- |
| `GOOGLE_CLIENT_ID` | `'YOUR_CLIENT_ID.apps.googleusercontent.com'` | OAuth client ID from the Google Cloud console |
| `GOOGLE_CLIENT_SECRET` | `'YOUR_CLIENT_SECRET'` | OAuth client secret |
| `GOOGLE_REDIRECT_URI` | `'https://your-domain.com/index.php?action=oauth_callback'` | Must match the console entry character for character, including the query string |
| `ALLOWED_EMAIL` | `'your.personal.email@gmail.com'` | The **only** account permitted to sign in. Compared case-insensitively |
| `ALLOWED_GOOGLE_SUB` | `''` | Optional second lock. Set to your numeric Google `sub` after the first login to bind the archive to that specific account even if the email is renamed |

`isConfigured()` treats any value beginning `YOUR_`, a redirect URI containing
`your-domain.com`, or an `ALLOWED_EMAIL` beginning `your.personal` as unconfigured. While
unconfigured the login card shows a "Setup required" note and `?action=login` returns 500.

### 5.3 Paths and limits

| Constant | Default | Meaning |
| --- | --- | --- |
| `PHOTOS_BASE_DIR` | `realpath('/absolute/path/to/private/photos') ?: ''` | Absolute filesystem path to the archive; outside the DocumentRoot is preferred |
| `ENABLE_VIEW_RESIZE` | `true` | Serve viewport-sized copies for display. Downloads are never affected |
| `VIEW_MAX_DIMENSION` | `2048` | Longest edge of a generated view image |
| `THUMB_MAX_DIMENSION` | `480` | Longest edge of drawer thumbnails |
| `MAX_DECODE_PIXELS` | `40000000` | Refuse to decode images above this pixel count (40 MP) to bound GD memory |
| `ALLOWED_EXTENSIONS` | `['jpg','jpeg','png','gif','webp','avif']` | Photo extensions, lowercase, no dots |
| `ALLOWED_VIDEO_EXTENSIONS` | `['mp4','m4v','mov','webm']` | Video extensions opened in the overlay player |
| `ALLOWED_DOCUMENT_EXTENSIONS` | `['txt','md']` | Text and Markdown documents; `.txt` is shown as plain text and `.md` as Markdown |
| `FFMPEG_PATH` | `''` | Absolute path to ffmpeg, or `''` to try `ffmpeg` on `PATH` |

### 5.4 Session and transport

| Constant | Default | Meaning |
| --- | --- | --- |
| `SESSION_NAME` | `'__Host-PhotoVaultSess'` | Cookie name. The `__Host-` prefix is dropped automatically on plain HTTP, because browsers reject the prefix without `Secure` |
| `SESSION_TTL_SECONDS` | `86400` | Idle **and** absolute lifetime (24 h). Both are enforced |
| `OAUTH_TTL_SECONDS` | `600` | How long an unfinished sign-in attempt stays valid |
| `ALLOW_INSECURE_LOCALHOST` | `false` | Development escape hatch. Only honoured for a request from `127.0.0.1` or `::1`. **Never enable in production** |
| `DEV_MODE` | `false` | Enables loopback-only mock authentication and mock photos for development. **Must remain false in production** |
| `ENABLE_THEME_ADDON` | `false` | Loads the optional palette picker only when its CSS and JavaScript files are installed under `htdocs/addons/themes/` |

Document types use their own allowlist: only `.txt` and `.md` are enabled by default; `.markdown`
and `.svg` are not accepted. Markdown output escapes raw HTML. Media extensions are separately
checked against `detectMime()`'s explicit MIME allowlist, so an unsupported extension is refused.

---

## 6. Routing reference

Everything is dispatched from `$_GET['action']`. The default is `browse`.

| Action | Method | Auth | Purpose |
| --- | --- | --- | --- |
| `browse` (default) | GET | yes | Renders the login card when signed out, the explorer when signed in. `dir` selects the folder |
| `login` | GET | no | Generates `state`, `nonce` and a PKCE verifier, then redirects to Google |
| `oauth_callback` | GET | no | Verifies `state` and the transaction age, exchanges the code, validates the ID token, regenerates the session, redirects to `index.php` |
| `logout` | POST | yes | Requires a valid CSRF token. Destroys the session and redirects to `index.php` |
| `stream` | GET, HEAD | yes | Serves the viewport-optimised image inline, or the video for playback. Supports ETag and byte ranges |
| `download` | GET, HEAD | yes | Serves the untouched original with `Content-Disposition: attachment`. Never resized, never ranged |
| `poster` | GET, HEAD | yes | Serves a cached JPEG poster frame for a video, generated with ffmpeg when available |
| anything else | — | yes | 404 message page |

`?dir=` is a path relative to the archive root: `?dir=2025-Trips/Barcelona`. `?path=` is a path
relative to the archive root pointing at a file: `?path=2025-Trips/Barcelona/IMG_001.jpg`.
Both are resolved through `resolveSafePath()` before anything touches the filesystem.

URLs are built by `url()`, which emits RFC 3986 query strings, so folder names with spaces,
accents or emoji round-trip correctly:

```php
url(['dir' => '2025-Trips/Barcelona'])   // index.php?dir=2025-Trips%2FBarcelona
```

---

## 7. Security model

Security is the primary design requirement of this project. This section documents what is
enforced, and why each control exists.

### 7.1 Authentication and single-account enforcement

**Session hardening, applied before `session_start()`:**

- `session.use_strict_mode = 1` — a client-supplied session ID that the server never issued is
  rejected, defeating session fixation by cookie injection.
- `session.use_only_cookies = 1` — session IDs are never accepted from the URL.
- `session.use_trans_sid = 0` — no session IDs are appended to links.
- Cookie parameters: `HttpOnly`, `Secure` when the request is HTTPS, `SameSite=Lax`.
- `gc_maxlifetime` is set to `SESSION_TTL_SECONDS` so the garbage collector agrees with the
  application's own timeout.

**Why `SameSite=Lax` and not `Strict`.** Google's redirect back to `oauth_callback` is a
top-level cross-site navigation. Under `Strict`, the browser withholds the session cookie on
that request, the server sees no session, and the CSRF `state` comparison fails — every login
breaks. `Lax` sends the cookie on top-level navigations, which is exactly the case the OAuth
callback needs.

**Timeouts.** `last_activity` is refreshed on every request; `created_at` is set once at login.
A session is destroyed and re-created when *either* exceeds `SESSION_TTL_SECONDS`, so an
actively used session still expires after 24 hours.

**OAuth hardening beyond the basics:**

| Control | Why it is there |
| --- | --- |
| `state` compared with `hash_equals()` | Constant-time comparison; prevents timing leaks |
| `state` unset before comparison | Single use — a replayed callback cannot pass |
| `oauth_started` timestamp | An unfinished attempt older than `OAUTH_TTL_SECONDS` is refused |
| `nonce` in the authorization request, verified in the ID token | Prevents ID-token replay from a different session |
| PKCE (`code_challenge` S256, `code_verifier` on exchange) | Binds the authorization code to this browser session |
| `unset()` of all transaction values on any outcome | No state survives a failure |
| `session_regenerate_id(true)` on success **and on rejection** | A hostile session ID cannot outlive a denied attempt |
| `aud`, `iss`, `exp` claims verified | The token really came from Google, for this client, and is still valid |
| `email_verified` must be `true` | An unverified address cannot claim the allowed email |
| Email compared with `strcasecmp()` after trimming | Matches Google's case-insensitive handling |
| `sub` compared with `hash_equals()` when `ALLOWED_GOOGLE_SUB` is set | Second lock, immune to email reassignment |
| Failures logged with `error_log()`, never echoed | An attacker learns nothing about which check failed |

**Default-deny.** `requireAuth()` runs at the top of every route except `login` and
`oauth_callback`. Unauthenticated requests to a binary endpoint receive a bare `401` with an
empty body; unauthenticated requests to the UI receive the login card. The session flag alone
is not trusted — the email and `sub` are re-verified on every request, so changing
`ALLOWED_EMAIL` invalidates existing sessions immediately.

### 7.2 Transport

Plain HTTP is refused with `400` before a session is ever created, because on HTTP the session
cookie cannot be `Secure` and the OAuth redirect URI cannot be HTTPS. The single exception is
`ALLOW_INSECURE_LOCALHOST`, which only applies when `REMOTE_ADDR` is a loopback address.
`Strict-Transport-Security` is emitted on HTTPS responses.

The application reads the request scheme from `$_SERVER['HTTPS']`. If you terminate TLS at a
proxy, configure the web server or FastCGI to set `HTTPS=on` from a **trusted** source — for
example `fastcgi_param HTTPS on;` in the vhost, or nginx's `map $http_x_forwarded_proto`. Never
pass a client-supplied `X-Forwarded-Proto` straight through, or an attacker can convince the
application it is on HTTPS while it is not.

### 7.3 Path traversal and filesystem isolation

`resolveSafePath(string $relativePath, bool $expectDir): ?string` is the single choke point for
every filesystem access. It returns an absolute real path inside the archive, or `null`.

1. Rejects null bytes.
2. Normalises `\` to `/` and trims leading/trailing slashes.
3. Rejects any segment that is empty, `.`, `..`, or begins with `.` — which also blocks
   `.git`, `.env`, `.DS_Store` and `.htaccess`.
4. Blocks `:` in segments on Windows (drive letters, NTFS alternate data streams).
5. Fails closed if `PHOTOS_BASE_DIR` is empty or not a directory.
6. Resolves the candidate with `realpath()`, so symlinks are followed before the jail test.
7. **Strict jail check** — the resolved path must equal the root or start with
   `root . DIRECTORY_SEPARATOR`.
8. **Canonical segment re-check** — the resolved path's segments are scanned again, so a
   symlink *inside* the jail that points at a dotfile is still refused. Relative-path checking
   alone cannot catch this, because the symlink's own name is innocent.
9. Requires `is_readable()`.
10. For a directory, requires `is_dir()`; for a file, requires `is_file()` and an extension in
    the allow-list.

Because `realpath()` runs before the jail check, a symlink pointing outside `files/` resolves
to its target and fails step 7. Because step 8 re-scans the resolved path, a symlink pointing
*inside* the jail at `.git/config` fails step 3.

### 7.4 HTTP security headers

Sent on every response:

```text
X-Frame-Options: DENY
X-Content-Type-Options: nosniff
Referrer-Policy: no-referrer
Permissions-Policy: camera=(), microphone=(), geolocation=()
Strict-Transport-Security: max-age=31536000        (HTTPS only)
Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-…' https://squidjam.github.io;
                         style-src 'self' 'unsafe-inline' https://squidjam.github.io;
                         img-src 'self' data: blob: https://lh3.googleusercontent.com;
                         media-src 'self'; connect-src 'self'; object-src 'none';
                         frame-ancestors 'none'; base-uri 'self'; form-action 'self'
Cache-Control: no-store                            (HTML responses)
```

Notable choices:

- **`script-src` uses a per-response nonce**, generated with `random_bytes(18)`, and does **not**
  allow `'unsafe-inline'` for scripts. The only external script origin is the FlexSlider host.
- **`style-src` needs `'unsafe-inline'`** because the explorer renders inline `<style>` blocks.
  The nonce is also emitted there where the markup allows it.
- **`img-src` allows `blob:`** so a poster frame captured in the browser from a `<video>`
  element can be displayed. `script-src` does not allow `blob:` — a blob is inert data here.
- **`object-src 'none'`** and **`frame-ancestors 'none'`** close plugin and framing vectors.
- **`media-src 'self'`** keeps video playback on the authenticated endpoint.

### 7.5 Input handling and output escaping

`e()` is the only way data reaches HTML:

```php
function e(string $val): string
{
    return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
```

`ENT_QUOTES` covers both quote styles (so attribute injection is blocked), and
`ENT_SUBSTITUTE` replaces malformed UTF-8 rather than returning an empty string, so a
malformed filename cannot blank out a page. Every filename, folder name, `alt` attribute,
`title` attribute and URL in the explorer passes through it.

`error_log()` is the only logging channel. Nothing about which check failed is ever rendered
to the browser.

### 7.6 Media delivery

- **MIME is verified, not assumed.** `detectMime()` runs `finfo` with `FILEINFO_MIME_TYPE` and
  requires the result to appear in an explicit per-extension allow-list. A `.html` file renamed
  to `.jpg` resolves to `text/html`, matches nothing, and gets `415`. If `finfo` is missing the
  function returns `null` — it fails closed, and the file is not served.
- **`X-Content-Type-Options: nosniff`** on every media response stops a browser from
  second-guessing the type.
- **Filenames in `Content-Disposition` are sanitised twice** — an ASCII-only form for legacy
  clients and an RFC 5987 `filename*=UTF-8''…` form for everyone else. The value does not
  include the directory path.
- **`?action=download` sends `Content-Disposition: attachment` with `Cache-Control: private,
  no-store`**, so a downloaded file cannot be resurrected from the browser cache after logout.
  Inline media may be cached privately for a day, with `must-revalidate`.
- **Path stripping** — the filename presented to the client is `basename()` of the *relative*
  path, so a Windows-style `..\..\secret.jpg` cannot leak directory structure into a response
  header.

### 7.7 What the application does not do

Documented so you can plan around it rather than discover it:

- **No rate limiting.** There is no per-IP throttle on `login` or on media endpoints. Put the
  archive behind a reverse proxy with a rate limit if it is exposed to the open internet.
- **No audit log beyond `error_log()`.** Failed sign-ins are recorded; successful page views
  are not.
- **No CSRF token on `GET` routes.** They are read-only. Every state-changing route (`logout`)
  is `POST` with a CSRF token.
- **No video download.** Video streams for playback; only images have a download action. This
  keeps `?action=download` a pure image endpoint with a single MIME policy.
- **No upload, delete, rename or edit.** The archive is read-only by design.

---

## 8. Google OAuth setup

### 8.1 Create the credentials

1. Open the [Google Cloud console](https://console.cloud.google.com/) and create or select a
   project. A dedicated project is easiest to reason about.
2. **APIs & Services → OAuth consent screen.** Choose *External*, fill in an app name and your
   support email, and add your own address as a **test user** while the app is unverified.
   You do not need Google verification for a single-user archive — publishing status
   *Testing* is sufficient, though test-user grants expire periodically.
3. **APIs & Services → Credentials → Create credentials → OAuth client ID.**
   - Application type: **Web application**.
   - Name: anything, e.g. `Photo archive`.
   - **Authorized redirect URIs:** add the full callback URL exactly as it appears in
     `GOOGLE_REDIRECT_URI`:

     ```text
     https://photos.example.com/index.php?action=oauth_callback
     ```

     The host, the path **and the query string** must all match. A trailing slash difference,
     an `http` instead of `https`, or a missing `?action=oauth_callback` produces
     `redirect_uri_mismatch` and the login will fail every time.
4. Copy the client ID and client secret into the configuration block.

### 8.2 Scope, and why it is small

The application requests `openid email profile`. That is the minimum needed to learn a verified
address and a display name. It does **not** request Drive, Photos, Gmail or any read access to
your Google data — and it would not be able to use them, since there is no API client beyond
the token exchange.

### 8.3 The flow, step by step

```text
Browser                    index.php                       Google
   │  GET ?action=login        │                             │
   ├──────────────────────────▶│                             │
   │                           │ state, nonce, PKCE verifier │
   │                           │ stored in the session       │
   │  302 to accounts.google.com + client_id + redirect_uri  │
   │◀──────────────────────────┤                             │
   ├────────────────────────────────────────────────────────▶│
   │                                                         │ account chooser
   │  302 to ?action=oauth_callback&code=…&state=…           │
   │◀────────────────────────────────────────────────────────┤
   ├──────────────────────────▶│                             │
   │                           │ state checked (hash_equals) │
   │                           │ age checked (600 s)         │
   │                           │ POST /token + code_verifier │
   │                           ├────────────────────────────▶│
   │                           │◀────────────────────────────┤ id_token
   │                           │ validate aud/iss/exp/nonce  │
   │                           │ email_verified, ALLOWED_EMAIL│
   │                           │ session_regenerate_id(true) │
   │  302 to index.php         │                             │
   │◀──────────────────────────┤                             │
```

### 8.4 Locking it down further

Once you have signed in successfully, your numeric `sub` is available in the ID token. Set
`ALLOWED_GOOGLE_SUB` to that value. From then on the archive is bound to that specific Google
account record, not merely to an email string — so even if the address is later reassigned to
someone else, they cannot get in.

You can read your `sub` by temporarily adding a log line in the callback, or by looking at any
ID token you decode during setup. Treat it as a secret; it is not, but there is no reason to
publish it.

---

## 9. Images: streaming, resizing and downloads

### 9.1 The two paths, and why they differ

This is the core performance decision in the project, and the reason `stream` and `download`
are separate routes rather than one route with a flag.

| | `?action=stream` | `?action=download` |
| --- | --- | --- |
| Purpose | Display in the slider | Save the file |
| Content | Viewport-sized copy when available | The untouched original |
| Max dimension | 2048 px | Unchanged |
| Quality | 85 | Unchanged |
| Cache | `private, max-age=86400, must-revalidate` | `private, no-store` |
| Ranges | Supported (needed for video seeking) | Ignored — always the whole file |
| ETag | Yes, with `304 Not Modified` | Yes for integrity, but never 304 |
| Disposition | `inline` | `attachment` |

Loading dozens of raw 8–15 MB camera JPEGs into a slider simultaneously will crash a mobile
browser. The resize cache solves that for display while downloads stay lossless.

### 9.2 The resize pipeline

`getOrCreateViewResizedImage(string $realPath, string $mime): string` returns a path — either a
cached derivative or the original.

1. Bail out to the original if `ENABLE_VIEW_RESIZE` is off, GD is not loaded, or the source is
   already smaller than `VIEW_MAX_DIMENSION`.
2. Read the dimensions with `getimagesize()`.
3. **Decode budget.** Compute the approximate memory the decode-and-scale would need
   (roughly `width × height × 12`, plus a 32 MB headroom allowance for the destination and
   rotation copies) and compare it against `memory_limit` minus current usage. If either the
   budget or `MAX_DECODE_PIXELS` would be exceeded, return the original rather than attempt a
   decode that would fatal. The function never calls `ini_set('memory_limit', …)`; it works
   within whatever the host allows.
4. **EXIF orientation.** For JPEG, `jpegOrientation()` reads the orientation tag and the image
   is rotated before scaling, and the reported width/height are swapped when needed. A photo
   shot in portrait appears upright in the slider without editing the file.
5. **Animated GIFs** are detected by scanning for multiple image descriptors and are streamed
   untouched — resizing would freeze the animation on its first frame.
6. Scale, then write atomically: the output goes to a `.tmp` file with `0600` permissions and
   is `rename()`d into place, so a concurrent request never reads a half-written cache entry.
7. On any failure, fall back to returning the original path.

### 9.3 Caching and ETags

`sendFile()` handles every binary response. It derives a strong ETag from a SHA-256 of a seed
string (path, mtime, size and content parameters) and compares it against a comma-separated
`If-None-Match` list, answering `304 Not Modified` with no body on a match. Scrolling back and
forth through a folder of photos is then instant, because the browser re-uses what it already
has.

`Cache-Control: private` is essential — the response is user-specific and must never land in a
shared proxy cache.

### 9.4 Byte ranges

Inline responses honour a single-range `Range: bytes=…` header and answer `206 Partial Content`
with a correct `Content-Range`. Both the `start-end` and suffix (`-N`) forms are supported, and
an unsatisfiable range gets `416` with `Content-Range: bytes */<size>`.

This exists primarily for video seeking. Downloads deliberately ignore `Range` — a partially
range-requested attachment is a corrupt file, not a feature.

---

## 10. Video: posters, seeking and the player

### 10.1 Poster frames

A poster is what makes a video look like a photograph in the slider. There are two ways to get
one, and the application picks automatically.

**Server-side, with ffmpeg.** If `ffmpeg` is on the `PATH` (or `FFMPEG_PATH` points at a
binary), `getOrCreateVideoPoster()` extracts a frame at 1 second — falling back to 0 seconds
for clips shorter than a second — scales it to `VIEW_MAX_DIMENSION`, and caches the JPEG. The
binary probe is itself cached for an hour. `poster` actions are served through the same
`sendFile()` machinery, so posters get ETags and a long private cache.

**Client-side, without ffmpeg.** When `queuePosters()` reaches a video whose poster is marked
`client`, it loads the video into an off-screen element, seeks to one second, draws the frame
to a `<canvas>` scaled to at most 1280 px, and converts it to a JPEG blob via `toBlob()`. That
object URL becomes the slide's image source. The URLs are tracked and revoked on `pagehide`
so a long browsing session does not leak memory.

**Capture is serialised, not fanned out.** One job runs at a time, and only for the current
slide and its immediate neighbours. An earlier revision queued up to 40 simultaneous video
decodes, which is enough to kill a phone; the queue exists to prevent exactly that.

**Graceful degradation.** With ffmpeg installed, a server poster can still fail on an unusual
codec. The client checks the poster response with a lightweight `HEAD` and, if the
`Content-Type` is not JPEG, falls back to capturing in the browser. The slider therefore shows
a real frame on nearly every file, whatever the codec.

### 10.2 Why the player does not use `?action=download`

The player streams from `?action=stream`, which supports ranges — that is what lets a user
scrub to the middle of a long recording without re-fetching the beginning. Container MIME is
preserved honestly (`video/quicktime` stays `video/quicktime`), so a browser that cannot decode
a particular `.mov` will report it rather than receive a mislabelled file.

### 10.3 The player UI

`<quicktime-modal>` is a custom element wrapping a native `<video>`.

**State.** The component tracks `isPlaying`, `currentTime`, `duration`, `buffered`, `volume`,
`isMuted`, `isFullscreen`, `isPiPActive` and `isControlsVisible`, updated from the element's own
`play`, `pause`, `timeupdate`, `progress`, `loadedmetadata`, `durationchange`, `ended`,
`volumechange` and `fullscreenchange` events.

**Controls.** A single flex row: play/pause, elapsed time, scrubber, remaining time (shown
negative), then a right-aligned group of mute with a slide-out volume slider, Picture-in-Picture,
download and fullscreen.

**The scrubber** draws three layers — a background track for total duration, a buffered bar
from `video.buffered`, and a progress bar for elapsed time — with a thumb that scales on hover.
It supports pointer and touch dragging, seeks during the drag, and guards against seeking before
metadata has loaded or to a non-finite time.

**Auto-hide.** The bar fades out after 2.5 s of inactivity during playback and returns on any
pointer movement. While paused it stays visible regardless of the cursor, so the controls you
need are always there when you stop. It also stays visible while anything inside it has
keyboard focus — otherwise a keyboard user would be tabbing into an invisible control.

**Accessibility.** Tab focus is trapped inside the modal and cycles at both ends, the rest of
the page is marked `inert` while it is open, `Escape` closes it, and focus returns to whatever
opened it. Closing removes the `src` and calls `load()` so the stream stops and the decoder is
released.

**Mobile.** Below 520 px the bar tightens its padding and gaps; on a touch-only device the
volume slider is hidden entirely, since there is no hover to reveal it.

---

## 11. The flex-slider integration

### 11.1 What `<flex-slider>` is — and what it is not

The slider is [`squidjam/FlexSlider`](https://github.com/squidjam/FlexSlider), a dependency-free
**web component**. It is *not* WooCommerce's legacy jQuery `.flexslider()` plugin, despite the
shared name. They are unrelated codebases with unrelated APIs.

The differences that matter:

| Legacy jQuery FlexSlider | This component |
| --- | --- |
| `$('.flexslider').flexslider({…})` | `<flex-slider …>` attributes |
| `<ul class="slides"><li>…</li></ul>` | plain `<img>` tags as direct children |
| Requires jQuery | No dependencies at all |
| `start` / `before` / `after` callbacks | `slide-start` / `slide-end` events |
| `slideshowSpeed: 7000` | `interval="7000"` |
| `directionNav: true` | `nav` |
| `controlNav: "thumbnails"` | `pager thumbs` |

The application loads the module, wraps `<img>` elements directly, and never loads jQuery.

### 11.2 How the component works internally

Knowing this is what explains the integration code:

- The element reads every `<img>` descendant's `src` and `alt`, and builds a shadow-DOM track
  of **passive copies** beside the slotted originals.
- The originals stay in the light DOM as the source of truth but are marked `inert` and
  `aria-hidden` and removed from the tab order, so they are neither announced twice nor
  clickable.
- All markup and CSS live in the shadow root; theming crosses the boundary only through CSS
  custom properties and `::part()`.
- The track is measured in pixels rather than assumed from image widths, so arbitrary image
  sizes work.
- Adding or removing an image rebuilds automatically; changing a `src` in place requires
  `refresh()`.
- `refresh()` tears down and rebuilds the track, preserving `currentIndex` when it can.

**Three consequences the integration had to handle:**

1. Changing an `<img src>` is not enough — the shadow copies must be rebuilt, which is why
   poster capture calls `slider.refresh()` and then restores the position with
   `slider.goTo(index, { instant: true })`.
2. The slider's own keyboard handling runs on a focusable frame inside the shadow root, so the
   controller only handles arrow keys when focus is *outside* the component.
3. A click that lands on an arrow or pager button must not be interpreted as "open the video".

### 11.3 The controller

The controller attaches to `slide-end` (which crosses the shadow boundary and carries
`{ index, slide, count }`), and drives the topbar:

1. Filename, with the full name in the `title` attribute.
2. Counter — `3 / 24`.
3. Resolution — `4032 × 3024`, EXIF-corrected.
4. File size, formatted by `formatBytes()`.
5. Modified date.
6. The Download button's `href`, so it always points at the visible photo.
7. `history.replaceState` with `#slide=<index>`, so a refresh restores the same photo. This
   matters on mobile, where a backgrounded tab may be discarded and reloaded.

If ffmpeg is absent and any slide is a video, the controller runs the poster queue. A
`MutationObserver` on the filename element catches folder changes that arrive without a
`slide-end` event.

### 11.4 The fallback

`useFallback()` runs immediately on load, before the component is defined, and again if the
component never upgrades. It provides the same experience with plain CSS and the trimmed-down
controller:

- `scroll-snap-type: x mandatory` with `scroll-snap-align: center` per image.
- Prev/next arrow buttons driven by `scrollTo({ left: index * clientWidth })`.
- Touch swipe and keyboard navigation, both native.

The point is that a blocked CDN, an offline host, or a browser without custom-element support
degrades to a working slider rather than a broken stage. Light-DOM images get
`min-width: 100%` and `object-fit: contain`, so a 21:9 panorama and a 9:16 portrait both sit
inside the viewport without clipping.

---

## 12. Rendering and viewport rules

### 12.1 The height chain

```css
:root {
  --topbar-h: 56px;
  --folderbar-h: 52px;   /* collapses to 0px when the folder has no subfolders */
}

html, body {
  height: 100dvh;
  width: 100vw;
  overflow: hidden;      /* no page scrollbars, ever */
  background: #0b0d10;
}

.viewer-stage {
  height: calc(100dvh - var(--topbar-h) - var(--folderbar-h));
}

flex-slider img {
  max-height: calc(100dvh - var(--topbar-h) - var(--folderbar-h));
  object-fit: contain;   /* the whole image always fits; nothing is cropped */
}
```

`100dvh` rather than `100vh` is deliberate: on mobile browsers `vh` resolves against the
largest possible viewport, so a `100vh` layout is taller than the screen whenever the URL bar
is showing, and the bottom of the photo is cut off. `100dvh` tracks the *dynamic* viewport and
stays correct as the bar appears and disappears.

`object-fit: contain` is what guarantees a 21:9 panorama and a 9:16 portrait both fit without
cropping or scrolling. The stage centres what is left over.

### 12.2 Breakpoints

| Condition | Effect |
| --- | --- |
| `max-height: 500px` and `orientation: landscape` | `--topbar-h: 44px`, `--folderbar-h: 40px`, metadata moves to a single centred row — maximum vertical space for the photograph |
| `max-width: 899px` | Modified date leaves the metadata line |
| `max-width: 639px` | Intermediate breadcrumbs collapse into `…`; Root and the current folder stay clickable; the avatar is hidden |
| `max-width: 479px` | Available breadcrumbs shrink; the metadata details move into the `ⓘ` popover; Download becomes icon-only; the counter stays prominent |
| `max-width: 520px` | Player control bar tightens; volume slider hidden on touch-only devices |

The topbar and folder ribbon also honour `env(safe-area-inset-*)`, so a notched phone in
landscape does not hide controls under the corner radius.

### 12.3 Theme tokens

```css
--surface:  #0b0d10;                    /* page background */
--elevated: #13171d;                    /* topbar, ribbon, drawer, cards */
--hairline: rgba(255, 255, 255, 0.08);  /* borders */
--accent:   #38bdf8;                    /* focus rings, active states, Download */
--text:     #f1f5f9;
--muted:    #94a3b8;
```

Flat and dark on purpose: no heavy shadows, no white panels, nothing that competes with the
photograph for attention.

---

## 13. View controls

A compact control bar sits below the slider stage, providing quick access to viewing options.
It appears only when the current folder contains photos or videos.

### 13.1 Fit modes

Control how images fill the viewport. Three buttons let you switch instantly:

| Mode | Key | Behaviour |
| --- | --- | --- |
| **Contain** (default) | `C` | The entire image is visible, letterboxed if the aspect ratio differs from the viewport. No cropping. |
| **Cover** | `V` | The viewport is completely filled. The image may be cropped at the edges if the aspect ratio differs. |
| **Fill** | `F` | The image is stretched to fill the viewport, distorting the aspect ratio to match. |

The active mode is highlighted in the accent colour. The setting persists for the current
folder view and resets when you navigate to another folder.

### 13.2 Slideshow

Auto-advance through the photos in the current folder.

- **Toggle** — click the slideshow button or press `S` to start/stop.
- **Speed** — a number input lets you set the interval from 1 to 30 seconds per slide
  (default 3 seconds, step 0.5). Changing the speed while running updates the timer
  immediately.
- **Visual indicator** — the slideshow button turns the accent colour and the group gets a
  `slideshow-active` class when running.
- **Navigation during slideshow** — pressing arrow keys or clicking a thumbnail jumps to that
  slide; the slideshow continues from the new position.

### 13.3 Rotation

Rotate the current image 90° clockwise.

- **Rotate** — click the rotate button or press `R`. Each click adds 90°, wrapping at 360°.
- **Reset on slide change** — rotation resets to 0° when you move to the next or previous
  slide, so each image starts upright.
- **Lock orientation** — click the lock button or press `L` to freeze the current rotation.
  While locked, pressing `R` has no effect and the rotation persists when you move to the next
  slide. Unlocking resets the rotation to 0°.

The lock button is highlighted when active. This is useful when you want to browse a folder of
photos that are all rotated the same way (e.g., all shot in landscape but stored as portrait).

### 13.4 Video activation

In addition to clicking a video thumbnail or the play badge:

| Key | Action |
| --- | --- |
| `Enter` | Open the video player when a video is active |
| `Space` | Open the video player when a video is active |

These keys only open the player when the active slide is a video and focus is on the page body
or slider, not when typing in a text field.

---

## 14. Keyboard shortcuts

| Key | Action |
| --- | --- |
| `ArrowRight` | Next photo |
| `ArrowLeft` | Previous photo |
| `Home` | Jump to first photo |
| `End` | Jump to last photo |
| `Backspace` | Parent folder |
| `Alt + ArrowUp` | Parent folder |
| `D` | Download the current photo |
| `G` | Toggle the thumbnail drawer |
| `S` | Toggle slideshow |
| `C` | Fit mode: Contain (default) |
| `V` | Fit mode: Cover |
| `F` | Fit mode: Fill |
| `R` | Rotate current image 90° clockwise |
| `L` | Toggle rotation lock |
| `Enter` / `Space` | Open video player (when active slide is a video) |
| `Escape` | Close the drawer, info popover, or video player |

Shortcuts are suppressed while a text field has focus and while the video player is open. Arrow
keys are suppressed while the slider itself has focus, because the component handles them.

---

## 15. Caching and the temp directory

Two caches live under `sys_get_temp_dir()`, in a subdirectory created `0700`:

| Cache | Key | Contents |
| --- | --- | --- |
| View images | Hash of path, mtime, size, max dimension and format | Resized JPEG or WebP |
| Video posters | Hash of path, mtime and size | JPEG poster frame |
| ffmpeg probe | Hash of the candidate binary path | `1` or `0`, valid for one hour |

**Security posture of the cache directory.** It refuses to use a path that already exists as a
symlink, requires the directory to be owner-only (`0700`), checks ownership when `posix` is
available, and writes every file through a `0600` temporary file that is renamed into place.
This matters because the cache holds derivatives of private photographs, and a world-readable
temp directory on a shared host would leak them.

**Invalidation.** Both caches are keyed on mtime and size, so replacing a photo with an edited
version produces a new key automatically. Nothing needs to be cleared by hand. To reclaim
space, delete the directory — it is rebuilt on demand.

```bash
# Inspect it
ls -la /tmp/photovault-*            # name depends on the host's temp dir

# Clear it
rm -rf /tmp/photovault-*
```

**Deployment note.** On hosts where each PHP-FPM pool has its own `sys_get_temp_dir()` — or
where the temp directory is cleared between requests — the cache simply misses more often. It
never causes an error; the original is streamed instead.

---

## 16. Tests

The suite exercises the **real application file**, not a reimplementation of it. It builds a
fake web context, runs a route, captures the output, and asserts against the specification.

### 16.1 Running the suite

```bash
php tests/app.runner.php
```

Optional environment:

| Variable | Purpose |
| --- | --- |
| `VIEWER_APP` | Path to the file under test. Defaults to `index.php` beside the tests |
| `VIEWER_TEST_ROOT` | Fixture tree root, containing `viewer/` and `files/` |
| `VIEWER_EXPECT_IMG_EXT` | Override the expected image extension list |
| `VIEWER_EXPECT_VID_EXT` | Override the expected video extension list |

The suite is plain PHP with no test framework, in keeping with the project's zero-dependency
rule. It prints a per-group `ok` / `FAIL` line, then a summary:

```text
Summary
-------
272 passed, 0 failed, 0 skipped (272 assertions)
```

Exit status is `0` on success and `1` when anything failed, so it drops straight into CI.

### 16.2 How the harness works

`run_app()` in `tests/Support/bootstrap.php`:

1. Copies the file under test into `<VIEWER_TEST_ROOT>/viewer/index.php`, because the
   application derives `PHOTOS_BASE_DIR` from `__DIR__ . '/../files'`. The fixture tree still
   holds every reference path in the spec.
2. Builds `$_SERVER` from a base web context (`REQUEST_METHOD`, `REMOTE_ADDR`, `HTTPS`,
   `SCRIPT_NAME`, `DOCUMENT_ROOT`, …) merged with per-test overrides.
3. Maps a route name onto `PATH_INFO` and `$_GET['action']`, so `action`-less queries exercise
   the default route.
4. Starts a session with a deterministic ID for authenticated tests, and leaves it unset for
   anonymous ones.
5. Includes the module and captures whatever it emits.

The bundled fixtures are deliberately adversarial: a symlink escaping the jail, a symlink that
stays inside it, a symlink to a dotfile, an image with the wrong extension, a folder of
`photo1`, `photo2`, `photo10` to pin natural sorting, a folder of subfolders with no images, and
a folder that is completely empty.

### 16.3 What the suite covers

| Group | Representative assertions |
| --- | --- |
| Module shape | Single file; no `include`/`require` of app code; no Composer; no jQuery; no `<ul class="slides">` |
| Security headers | `DENY`, `nosniff`, `no-referrer`, `Permissions-Policy`, and every CSP directive including `frame-ancestors 'none'` |
| Session | `HttpOnly`; `SameSite=Lax`; `use_strict_mode`; `use_only_cookies`; idle **and** absolute timeout; `__Host-` prefix dropped on HTTP |
| OAuth | `response_type=code`; `prompt=select_account`; a 64-hex `state`; PKCE S256; `code_verifier` sent; token validated via Google; `aud`, `iss`, `exp`, `email_verified`; `sub` lock; 403 on rejection |
| Router | Default is `browse`; every binary route calls `requireAuth(true)`; logout is POST + CSRF + 405; `Allow: GET, HEAD` |
| Path resolution | Null bytes; backslash normalisation; `.` and `..`; dot-prefixed segments; empty base; `str_starts_with` jail test; canonical re-scan; `is_dir`/`is_file` |
| Traversal (live) | Eight attacks — `../`, `../../etc/passwd`, `alpha/../../index.php`, `.env`, `.git/config`, `.\. hidden`, null byte — every one expects 404 |
| Symlinks (live) | Escaping link 404; inside-jail link 200; link to a dotfile 404 |
| Streaming | Verified MIME; inline + nosniff; ETag issued; `304` on match; comma-separated `If-None-Match`; `206` with exact bytes; `416` unsatisfiable; `415` for a renamed file |
| Download | `attachment`; `Content-Length` equals the original; body byte-identical; `Range` ignored; `no-store` |
| Resize cache | GD-gated; `sys_get_temp_dir()`; `0700` and symlink-refusing; keyed on mtime; EXIF applied; never raises `memory_limit` |
| Browse | Natural order (`photo2` before `photo10`); per-slide `data-dimensions` / `data-filesize` / `data-modified`; one `.counter`; video beside image; chips with counts; parent link; disabled parent at root |
| Empty states | "No photos or folders here"; folder cards when subfolders exist; `no-folders` class collapses the ribbon |
| Slider | `<img>` directly inside `<flex-slider>`; `goTo`/`refresh` used; `slide-end` listened for; `scroll-snap-type` fallback present |
| Viewport CSS | `object-fit: contain`; the `calc(100dvh - …)` chain; 44/40 px landscape compaction; `--folderbar-h: 0px`; safe-area insets |
| Shortcuts | `ArrowRight`, `Backspace`, `Alt+ArrowUp`, `d`, `g`, `Escape`; `replaceState` `#slide=`; drawer focus restore |
| Player | `quicktime-modal` defined; all nine state variables; `backdrop-filter: blur(12px)`; `bottom: 16px`; inactivity auto-hide; controls stay visible while paused; buffered bar; non-finite duration guard; PiP feature detection; Fullscreen API; focus trap; `inert` background; poster queue; blob revocation |
| Configuration | All 17 constants defined; the config block precedes the first `header()` call; `isConfigured()` present |

### 16.4 JavaScript coverage

The viewer controller is validated separately, under a mock DOM, because the sandbox used to
build this project has no browser. It covers the topbar sync (filename, counter, download URL,
metadata), `goTo` clamping at both ends, `history.replaceState`, drawer and popover
ARIA/`aria-expanded` handling with focus restore, the hand-off to the component with the
current index preserved, and time formatting for `0`, `65`, `3661`, `-1`, `Infinity` and `NaN`
seconds.

**What this does not cover, and cannot:** pixels. Layout, gesture feel, and video scrubbing on a
real device need a real browser. See [Operational checklist](#19-operational-checklist) for the
manual pass.

### 16.5 What is not automated

| Area | Why | What to do instead |
| --- | --- | --- |
| The OAuth round-trip | Needs a real Google client and an HTTPS endpoint | Sign in once against staging per release |
| `php -l` | The build sandbox has no PHP binary | Run it as a pre-commit hook (below) |
| Pixel layout | Needs a browser | The manual checklist |
| Video seeking | Needs a browser and a real file | Scrub to 90 % of a long mp4 |

### 16.6 Wiring the syntax check

Since the whole application is one file, a syntax error takes the entire site down. Make the
check unmissable:

```bash
# .git/hooks/pre-commit
#!/bin/sh
set -e
php -l index.php
php -l tests/app.runner.php
```

```yaml
# .github/workflows/ci.yml
name: ci
on: [push, pull_request]
jobs:
  test:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.2'
          extensions: curl, fileinfo, gd, exif
      - run: php -l index.php
      - run: php tests/app.runner.php
```

---

## 17. Deploying to shared hosting

This section covers deploying squiddy-viewer to a typical shared hosting environment (e.g.,
cPanel, Plesk, or similar control panel–based hosts). The steps assume you have SSH/console
access and can edit PHP files; adjust for your host's interface.

### 17.1 Prerequisites

Before you begin, confirm your host supports:

- **PHP 8.1 or newer** — check with `php -v` or your hosting control panel.
- **Required extensions:** `curl`, `fileinfo`, `json`, `session` — check with `php -m`.
- **Optional but recommended:** `gd` (for viewport resizing), `exif` (for JPEG auto-rotation).
- **HTTPS** — most shared hosts offer free Let's Encrypt SSL certificates through the control
  panel. Enable it for your domain before proceeding.
- **PHP-FPM or mod_php** — both work; PHP-FPM is preferred for performance.

If your host runs PHP 7.x or older, the application will not work. Contact your host about
upgrading or choose a different host.

### 17.2 Directory structure on shared hosting

Generate the package locally from the repository root with `php build.php`. Upload the full contents
of `dist/htdocs/` to the host's configured DocumentRoot, including hidden `.htaccess` files. Keep
the real config and, when possible, the photo archive outside that public directory. A typical
`public_html` layout is:

```text
/home/yourusername/
├── config.php                 # private; copied from dist/config.example.php
├── private-photos/            # private archive; never upload under public_html
└── public_html/               # DocumentRoot; upload all of dist/htdocs/ here
    ├── .htaccess              # copied from dist/htdocs/.htaccess
    ├── index.php
    ├── styles.css
    └── files/
        └── .htaccess          # copied from dist/htdocs/files/.htaccess
```

In this preferred layout, put photos in `private-photos/` and set `PHOTOS_BASE_DIR` to its absolute
path. The generated `public_html/files/` contains only `.htaccess`, ready as an alternate archive
location if your host cannot provide private storage. Use it only when Apache honors the rules;
verify a direct URL to a photo returns `403` before uploading personal files.

If the host lets you set the DocumentRoot, `htdocs/` can be used directly, with `config.php`
beside it. If you install the app in a subdirectory such as `public_html/viewer/`, configure the
server-side `SQUIDDY_VIEWER_CONFIG` variable to point to a config file outside the web root;
otherwise the default adjacent config path may resolve inside the public tree.

### 17.3 Building and configuring the package

Run the builder locally, then copy the generated app files (including both hidden Apache rules)
and safe config template:

```bash
php build.php
mkdir -p ~/public_html ~/public_html/files ~/private-photos
cp -R dist/htdocs/. ~/public_html/
cp dist/config.example.php ~/config.php
```

Edit `~/config.php` using your host's file manager or editor. Set the Google OAuth client ID and
secret, exact redirect URI, `ALLOWED_EMAIL`, and `PHOTOS_BASE_DIR` to the archive's absolute
filesystem path (for example `/home/yourusername/private-photos`). If the host only allows media
inside the public tree, use `/home/yourusername/public_html/files` only after confirming Apache
enforces `public_html/.htaccess` and `public_html/files/.htaccess`; direct photo URLs must return
`403`. Keep `DEV_MODE` and
`ALLOW_INSECURE_LOCALHOST` set to `false`; leave optional settings at their defaults unless you
have a specific reason to change them. Copy your personal photos to `~/private-photos/` using the
host's secure file manager, SFTP, or SSH.

Set file permissions so the PHP process can read the config and archive, but unrelated users
cannot; do not make the config world-readable or the archive world-writable. If the archive is
not at the default path shown in your `config.php`, update `PHOTOS_BASE_DIR`; it is not inferred
from the app's public URL or folder name.

The OAuth redirect URI is based on the app's actual URL. For an app served at the domain root it
will resemble `https://your-domain.com/index.php?action=oauth_callback`; under `/viewer/` it will
resemble `https://your-domain.com/viewer/index.php?action=oauth_callback`. Register the exact
value in Google Cloud and in the private config.

Most shared hosts do not provide an `ffmpeg` binary. Leave `FFMPEG_PATH` empty unless the host
confirms it is available; the browser can capture video poster frames instead.

### 17.4 Setting up Google OAuth

Follow the steps in [Section 8](#8-google-oauth-setup) above. The critical detail for shared
hosting is that the **Authorized redirect URI** in the Google Cloud console and `config.php` must
match exactly. For example, if the app is installed under `/viewer/`:

```
https://your-domain.com/viewer/index.php?action=oauth_callback
```

Use the path that matches where the host actually serves `index.php`; a mismatch is a common cause
of login failures.

### 17.5 Enabling HTTPS

Most shared hosts offer Let's Encrypt SSL through the control panel:

**cPanel:**
1. Log in to cPanel.
2. Navigate to **SSL/TLS** → **Manage SSL sites**.
3. Select your domain and click **Install** for Let's Encrypt.
4. Enable **Force HTTPS Redirect** if available.

**Plesk:**
1. Go to **Domains** → your-domain.com → **SSL/TLS Certificates**.
2. Click **Let's Encrypt** → **Order and Install**.
3. Enable **Redirect to HTTPS**.

After enabling HTTPS, verify with:
```bash
curl -I https://your-domain.com/viewer/
```

You should see `HTTP/2 200` (or similar) and security headers.

### 17.6 Securing the photo archive

The recommended archive location is outside the web server's DocumentRoot. Do not rely on a hidden
folder name or an unverified server rule. If the host forces the archive under the public tree,
place it in `htdocs/files/`, upload the package's two `.htaccess` files, and verify direct media
URLs return `403` on the live Apache host. Confirm the absolute `PHOTOS_BASE_DIR` in the private
config points to the chosen archive location. The application serves media through authenticated
PHP routes; the nested Apache rule must block direct static requests.

### 17.7 Web-server and PHP configuration

Use the hosting control panel to enable HTTPS and disable directory listings, following the host's
documentation. The app requires no rewrite rules or upload limits. Do not use a blanket rule that
denies access to every file except `index.php`: the public `styles.css` asset must also be
accessible for the interface to render correctly.

If the host allows PHP settings, use its documented method to provide adequate memory for image
processing. Avoid copying generic `php_value` directives into `.htaccess` without confirming
support; on PHP-FPM/FastCGI they may cause HTTP 500 errors. Set `SQUIDDY_VIEWER_CONFIG` through the
host's environment-variable facility if the app's config file is not in its default private
location; never put the real config in the public web root.

### 17.8 File permissions

Use the least-permissive ownership and permissions supported by the host. The PHP process must
be able to read `config.php` and the archive, but other hosting accounts should not; the archive
must not be writable by the web process unless the host requires it. Do not make private files
world-writable. The public `index.php` and `styles.css` should be readable by the web server, and
the private config should remain outside the DocumentRoot with restricted read permissions.

### 17.9 Testing the deployment

1. **Syntax check:**
   ```bash
   php -l ~/public_html/index.php
   ```
   Should output `No syntax errors detected`.

2. **Open the application:**
   Navigate to the app's public URL, for example `https://your-domain.com/` if
   `public_html/` is the DocumentRoot.

3. **Verify login:**
   - You should see the login screen with a Google sign-in button.
   - Click the button, sign in with your allowed Google account.
   - You should be redirected to the photo browser.

4. **Verify photo access:**
   - Browse folders, view photos, check the topbar metadata.
   - Try downloading a photo — it should be the full-resolution original.
   - Try navigating to a parent folder and into subfolders.

5. **Verify security:**
   - In a private browser window, request the app's `?action=stream&path=family_portrait.jpg` route while logged out; it must not return the image.
   - Try the app's `?action=browse&dir=..` route; path traversal must be rejected.
   - Confirm there is no public URL that serves files from the private archive or `config.php`.

### 17.10 Adding new photos

To add new photos, copy them to the private directory configured as `PHOTOS_BASE_DIR` (for
example, `~/private-photos/`):

```bash
# Add a new folder
cp -r ~/Pictures/2026-Events ~/private-photos/

# Add individual files
cp ~/Pictures/new_photo.jpg ~/private-photos/
```

The application picks up new files immediately — no cache clearing or restart needed. The resize
cache is generated on first view.

### 17.11 Updating the application

To update to a new version, build a fresh package locally from the project root and upload both
public application files (`index.php` and `styles.css`) from `dist/htdocs/`:

```bash
php build.php

# Verify syntax
php -l ~/public_html/index.php
```

Back up the current public files before replacing them. Keep the real `config.php` and photo
archive in place; never overwrite the private config with the template or put it in the public
directory. Review `config.example.php` for newly added settings and migrate only intentional
customizations.

### 17.12 Shared hosting limitations to be aware of

| Limitation | Impact | Workaround |
| --- | --- | --- |
| No ffmpeg | Video posters captured in-browser instead of server-side | Accept the slight delay on first view, or pre-convert videos to include a poster |
| Low memory limit (e.g., 128M) | Very large images (>40 MP) are streamed as-is | The app handles this gracefully; downloads are always full-resolution |
| No SSH access | Cannot run commands; must use file manager | Use the control panel's file manager to create directories and upload files |
| PHP version < 8.1 | Application will not run | Contact host about upgrading or choose a different host |
| Shared IP for SSL | Some older hosts use shared IPs that complicate Let's Encrypt | Most modern hosts handle this; ask your host if you're unsure |

---

## 18. Troubleshooting

**Every request shows "HTTPS is required".**
The application refuses plain HTTP before creating a session. Confirm the web server or FastCGI
passes `HTTPS=on`. If you terminate TLS at a proxy, map the scheme from a trusted source. For
local development only, set `ALLOW_INSECURE_LOCALHOST` to `true` and browse from
`http://127.0.0.1/` — a request from any other address is still refused.

**"Photo folder not found" (500).**
Check that `PHOTOS_BASE_DIR` in the private `config.php` is the absolute path to an existing,
readable directory. The archive path is configured independently of the public app location; it is
not automatically inferred from `index.php`. If it points to `htdocs/files/`, also confirm Apache
is enforcing `htdocs/files/.htaccess` before trusting the in-web-root archive location.

**Sign-in fails with `redirect_uri_mismatch`.**
The URI in the Google console must match `GOOGLE_REDIRECT_URI` exactly — scheme, host, path
**and** the `?action=oauth_callback` query. `https://example.com/` and
`https://example.com/index.php?action=oauth_callback` are different URIs to Google.

**403 Access Denied after signing in successfully.**
The account's verified email does not match `ALLOWED_EMAIL`, or `ALLOWED_GOOGLE_SUB` is set and
does not match. Both are compared after trimming, and the email case-insensitively. The exact
reason is in the PHP error log, never on the page.

**The callback says the sign-in "expired or did not originate from this site".**
Either more than `OAUTH_TTL_SECONDS` passed between starting and finishing (common if you left
the account chooser open), or the session cookie was dropped. If it happens consistently,
verify the cookie is actually being set — `SameSite=Lax` and `Secure` both require a correct
HTTPS setup, and a `__Host-` prefixed cookie is refused outright without `Secure`.

**Photos are slow to load and the server works hard.**
`gd` is probably not installed, so every view streams the full-size original. Check with
`php -m | grep gd`. This is also the case for images whose decode would exceed
`MAX_DECODE_PIXELS` — extreme panoramas are streamed as-is by design.

**Images are sideways.**
The `exif` extension is missing, so the orientation tag could not be applied. Install it, or
rotate the files. Only JPEG carries this tag.

**Video thumbnails are black squares.**
Most likely the browser could not decode the file, or the poster capture timed out (it gives up
after 15 s). Install ffmpeg so the server can generate posters instead:
`FFMPEG_PATH='/usr/bin/ffmpeg'`. Verify with `ffmpeg -version`.

**A `.mov` plays in one browser but not another.**
Container MIME is reported honestly, and `.mov` is a container that may hold codecs a given
browser cannot decode. Convert to H.264 MP4 for universal playback:
`ffmpeg -i clip.mov -c:v libx264 -crf 20 -c:a aac clip.mp4`.

**The slider is inert and shows a single image.**
The `squidjam.github.io` module did not load — check the CSP and the network tab. The fallback
should still give you a swipeable, arrow-navigable strip; if it does not, report it, because
that is a bug in the fallback rather than an expected degradation.

**Layout breaks after an edit.**
Re-run `php -l`, then clear the browser cache. HTML responses carry `no-store`, but a stale
service worker or disk cache can still serve old markup.

---

## 19. Operational checklist

### Before first deploy

- [ ] `php -l index.php` passes on the target host
- [ ] `php -m` shows `curl`, `fileinfo`, `json`, `session`
- [ ] DocumentRoot is `htdocs/`; `config.php` and (preferably) the archive are outside it
- [ ] Both `.htaccess` files were uploaded; if using `htdocs/files/`, a direct photo URL returns `403`
- [ ] The private `config.php` has valid OAuth values, `ALLOWED_EMAIL`, and `PHOTOS_BASE_DIR`
- [ ] `DEV_MODE` is `false`; no mock data or development authentication is enabled
- [ ] The redirect URI matches the Google console entry exactly
- [ ] HTTPS works and the redirect from HTTP is in place
- [ ] `ALLOW_INSECURE_LOCALHOST` is `false`
- [ ] `php tests/app.runner.php` exits `0`

### After first sign-in

- [ ] `ALLOWED_GOOGLE_SUB` is set to your `sub`, and a second sign-in still works
- [ ] Signing in with a different Google account returns 403
- [ ] `?action=stream&path=../index.php` returns 404
- [ ] A download's byte count matches `ls -l` on the server
- [ ] The same download URL after logout returns 401 and is not served from cache
- [ ] Photos appear in natural order, with correct dimensions and file sizes in the topbar

### Manual device pass (not automatable here)

- [ ] A 9:16 portrait and a 21:9 panorama, on desktop, phone portrait and phone landscape
- [ ] No page scrollbars, no clipping, `object-fit: contain` holding
- [ ] Phone landscape shows the compact 44/40 px bars
- [ ] A folder with no subfolders reclaims the ribbon's height
- [ ] Below 480 px the metadata collapses into `ⓘ` and the counter stays readable
- [ ] Breadcrumbs truncate but Root and the current folder stay clickable
- [ ] The drawer opens, jumps to a thumbnail, and returns focus on close
- [ ] Drawer: search filters thumbnails, sort and type filter work, thumbnail size changes
- [ ] Video: poster in the slider, overlay plays, scrub to 90 %, PiP, fullscreen, auto-hide
- [ ] View controls: fit modes (C/V/F) change image fit, slideshow (S) auto-advances, rotation (R) rotates, lock (L) preserves rotation
- [ ] Keyboard: arrows, `Home`/`End`, `Backspace`, `D`, `G`, `S`, `C`, `V`, `F`, `R`, `L`, `Enter`/`Space` (video), `Escape`

---

## 20. Repository layout

```text
squiddy-viewer/
├── index.php              # application entry point; loads external config.php
├── styles.css             # application stylesheet
├── addons/themes/          # optional theme add-on source; not in the default package
│   ├── themes.css
│   └── themes.js
├── config.example.php     # safe template copied to private config.php
├── build.php              # generates dist/ from application inputs
├── packaging/             # tracked templates copied into the distribution
│   ├── htdocs/
│   │   ├── .htaccess       # document-root rules
│   │   └── files/.htaccess # denies direct access to an in-web-root archive
│   └── themes-addon.README.md # install steps copied into the optional add-on package
├── SPEC.md                # the specification this was built against
├── README.md              # this document
├── .gitignore             # ignores local config and cache artefacts
├── .junie/                # agent guidelines and plans (git-ignored)
└── tests/
    ├── app.runner.php     # entry point: php tests/app.runner.php
    ├── Support/
    │   ├── bootstrap.php  # fake web context + run_app()
    │   ├── functions.php  # assertion helpers
    │   └── …              # one file per assertion group
    └── fixtures/
        └── root/
            ├── viewer/    # index.php is copied here for each run
            ├── files/     # adversarial fixture tree
            └── viewer-test-config.php
```

Run `php build.php` to generate the ignored core `dist/` package. It contains `config.example.php`,
`htdocs/index.php`, `htdocs/styles.css`, and both `.htaccess` files at their documented locations.
The `htdocs/files/` folder is created but no private credentials or personal media are included.
Run `php build.php --themes-addon` separately to generate `dist/themes-addon/`; this does not add
theme files to the core package. Upload the add-on's `htdocs/addons/themes/` folder only when
`ENABLE_THEME_ADDON` is enabled in the private config.

### Contributing

1. Edit `index.php`, `styles.css`, or `config.example.php` as appropriate.
2. `php -l index.php` — a syntax error takes the whole site down.
3. `php tests/app.runner.php` — the suite is fast and requires no infrastructure.
4. Run `php build.php` and inspect `dist/` before distributing a package.
5. If you change a documented value, update `EXPECT` in the test runner *and* the relevant
   table in this README. A drift between the two is the most common source of confusion here.
6. Keep application logic in the single entry point; configuration and static assets remain separate.

---

## 21. Licence and credits

- **Application code:** written for this project.
- **Slider:** [`squidjam/FlexSlider`](https://github.com/squidjam/FlexSlider) — a dependency-free
  rewrite of FlexSlider 2 as a web component, GPL-2.0-or-later. Loaded from
  `https://squidjam.github.io/FlexSlider/flex-slider.js`.
- **FlexSlider 2,** originally by WooThemes (Tyler Smith), GPL-2.0-or-later — the lineage the
  web component descends from.
- **Icons:** inline SVG drawn for this project; no icon font, no external sprite.
- **Typefaces:** system stack only (`system-ui`, `-apple-system`, `Segoe UI`, `Roboto`,
  `SF Pro Text` for the player readouts). Nothing is downloaded, nothing is licensed.
- **Fonts and assets:** none are bundled, so there is nothing to attribute beyond the above.

If you deploy this publicly, keep the FlexSlider attribution — the component is GPL-2.0-or-later,
and that licence travels with the code.
