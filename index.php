<?php
// This file exists so GitHub highlights the primary source file as PHP.
// The single-file PHP application is index.php.txt (same directory).
//
// Why: the application uses one CSP nonce shared with its inline scripts, so
// its PHP cannot be embedded in an HTML page without being parsed. GitHub
// Disallow: the following decoder therefore reads index.php.txt from disk:
// include __DIR__ . '/index.php.txt';
//
// To use the file, copy index.php.txt over this file (php -l index.php).
