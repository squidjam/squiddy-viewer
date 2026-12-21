<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$argument = $argv[1] ?? '';
if (!in_array($argument, ['', '--themes-addon'], true) || count($argv) > 2) {
    fwrite(STDERR, "Usage: php build.php [--themes-addon]\n");
    exit(2);
}

$buildThemesAddon = $argument === '--themes-addon';
$distDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'dist';
$htdocsDirectory = $distDirectory . DIRECTORY_SEPARATOR . 'htdocs';
$filesDirectory = $htdocsDirectory . DIRECTORY_SEPARATOR . 'files';
$themesPackageDirectory = $distDirectory . DIRECTORY_SEPARATOR . 'themes-addon';
$themesHtdocsDirectory = $themesPackageDirectory . DIRECTORY_SEPARATOR . 'htdocs';
$themesAddonDirectory = $themesHtdocsDirectory . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'themes';

try {
    $directories = $buildThemesAddon
        ? [$distDirectory, $themesPackageDirectory, $themesHtdocsDirectory,
            $themesHtdocsDirectory . DIRECTORY_SEPARATOR . 'addons', $themesAddonDirectory]
        : [$distDirectory, $htdocsDirectory, $filesDirectory];
    foreach ($directories as $directory) {
        if (is_link($directory)) {
            throw new RuntimeException('Refusing to write through a symbolic link.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the package directory.');
        }
    }

    $files = $buildThemesAddon
        ? [
            __DIR__ . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . 'themes.css' => $themesAddonDirectory . DIRECTORY_SEPARATOR . 'themes.css',
            __DIR__ . DIRECTORY_SEPARATOR . 'addons' . DIRECTORY_SEPARATOR . 'themes' . DIRECTORY_SEPARATOR . 'themes.js' => $themesAddonDirectory . DIRECTORY_SEPARATOR . 'themes.js',
            __DIR__ . DIRECTORY_SEPARATOR . 'packaging' . DIRECTORY_SEPARATOR . 'themes-addon.README.md' => $themesPackageDirectory . DIRECTORY_SEPARATOR . 'README.md',
        ]
        : [
            __DIR__ . DIRECTORY_SEPARATOR . 'index.php' => $htdocsDirectory . DIRECTORY_SEPARATOR . 'index.php',
            __DIR__ . DIRECTORY_SEPARATOR . 'styles.css' => $htdocsDirectory . DIRECTORY_SEPARATOR . 'styles.css',
            __DIR__ . DIRECTORY_SEPARATOR . 'config.example.php' => $distDirectory . DIRECTORY_SEPARATOR . 'config.example.php',
            __DIR__ . DIRECTORY_SEPARATOR . 'packaging' . DIRECTORY_SEPARATOR . 'htdocs' . DIRECTORY_SEPARATOR . '.htaccess' => $htdocsDirectory . DIRECTORY_SEPARATOR . '.htaccess',
            __DIR__ . DIRECTORY_SEPARATOR . 'packaging' . DIRECTORY_SEPARATOR . 'htdocs' . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . '.htaccess' => $filesDirectory . DIRECTORY_SEPARATOR . '.htaccess',
        ];

    foreach ($files as $source => $destination) {
        if (!is_file($source) || !is_readable($source) || is_link($destination) || !copy($source, $destination)) {
            throw new RuntimeException('Could not copy a required package file.');
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Build failed: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, $buildThemesAddon
    ? "Optional themes add-on generated in dist/themes-addon/.\n"
    : "Package generated in dist/ (config.example.php, htdocs/index.php, styles.css, .htaccess, and files/.htaccess).\n");
