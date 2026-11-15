<?php
declare(strict_types=1);

// Read the nowdoc out of tests/Support/app_source.php and write it to index.php.
// Run from the repository root:  php tests/tools/extract.php

$carrier = __DIR__ . '/../Support/app_source.php';
$target  = dirname(__DIR__, 2) . '/index.php';
$marker  = 'VIEWER_APP_SOURCE';

$raw = (string) file_get_contents($carrier);
$open = "<<<'" . $marker . "'\n";
$start = strpos($raw, $open);
$end = strrpos($raw, $marker . ';');
if ($start === false || $end === false || $end <= $start) {
    fwrite(STDERR, "carrier does not contain the nowdoc\n");
    exit(2);
}
$body = substr($raw, $start + strlen($open), $end - $start - strlen($open));
if (!str_starts_with($body, '<?php') || !str_contains($body, 'resolveSafePath')) {
    fwrite(STDERR, "extracted body does not look like the application\n");
    exit(2);
}
file_put_contents($target, $body);
echo 'wrote ' . strlen($body) . " bytes to " . realpath($target) . "\n";
