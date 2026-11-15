<?php
declare(strict_types=1);

/**
 * Rebuild the fixture tree.
 *
 *   php tests/fixtures/setup.php
 *
 * Symlinks and a disguised file cannot be committed reliably, so they are
 * created here from tests/fixtures/binary.json. The runner calls the same
 * functions, so running this by hand is never required.
 */

function fixture_binary_manifest(): array
{
    $path = __DIR__ . '/binary.json';
    if (!is_file($path)) {
        return [];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    return is_array($decoded) ? $decoded : [];
}

/** Relative path => symlink target. Targets are relative so the tree can move. */
function fixture_symlinks(): array
{
    return [
        'link-out.png'    => '../../outside-the-jail.png', // escapes files/
        'link-in.png'     => 'alpha/one.png',              // stays inside files/
        'link-hidden.png' => '.hidden.png',                // points at a dotfile
    ];
}

function fixture_build(string $baseDir): array
{
    $written = ['files' => 0, 'links' => 0, 'renamed' => 0];

    foreach (fixture_binary_manifest() as $relative => $encoded) {
        $target = $baseDir . '/' . $relative;
        $dir    = dirname($target);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        if (!is_file($target) || is_link($target)) {
            if (is_link($target)) {
                unlink($target);
            }
            file_put_contents($target, (string) base64_decode($encoded, true));
            $written['files']++;
        }
    }

    foreach (fixture_symlinks() as $name => $linkTarget) {
        $link = $baseDir . '/' . $name;
        if (is_link($link)) {
            if (readlink($link) === $linkTarget) {
                continue;
            }
            unlink($link);
        } elseif (file_exists($link)) {
            unlink($link);
        }
        symlink($linkTarget, $link);
        $written['links']++;
    }

    /* An HTML file wearing a .jpg name: MIME validation must refuse it. The
       .disabled suffix only exists so the repository can carry the fixture. */
    $staged = $baseDir . '/not-an-image.jpg.disabled';
    $live   = $baseDir . '/not-an-image.jpg';
    if (is_file($staged) && !is_file($live)) {
        if (rename($staged, $live)) {
            $written['renamed']++;
        }
    }

    return $written;
}

/* Command-line entry point, for rebuilding by hand. */
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === realpath(__FILE__)) {
    $base = __DIR__ . '/root/files';
    if (!is_dir($base) && !mkdir($base, 0777, true) && !is_dir($base)) {
        fwrite(STDERR, "cannot create $base\n");
        exit(1);
    }
    $counts = fixture_build($base);
    echo 'fixtures: ' . $counts['files'] . ' files written, '
        . $counts['links'] . ' symlinks created, '
        . $counts['renamed'] . " renamed\n";
    foreach (fixture_symlinks() as $name => $target) {
        $link = $base . '/' . $name;
        $ok   = is_link($link) && readlink($link) === $target;
        echo ($ok ? '  ok   ' : '  FAIL ') . $name . ' -> ' . $target . "\n";
    }
    exit(0);
}
