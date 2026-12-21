<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$distDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'dist';
$htdocsDirectory = $distDirectory . DIRECTORY_SEPARATOR . 'htdocs';
$filesDirectory = $htdocsDirectory . DIRECTORY_SEPARATOR . 'files';

try {
    foreach ([$distDirectory, $htdocsDirectory, $filesDirectory] as $directory) {
        if (is_link($directory)) {
            throw new RuntimeException('Refusing to write through a symbolic link.');
        }
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the package directory.');
        }
    }

    $files = [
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

fwrite(STDOUT, "Package generated in dist/ (config.example.php, htdocs/index.php, styles.css, .htaccess, and files/.htaccess).\n");
