#!/bin/sh
# Verify and run the suite. Usage: sh tests/run.sh
set -e
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
echo "== syntax =="
php -l index.php
echo "== fixtures =="
php tests/fixtures/setup.php
echo "== suite =="
php tests/app.runner.php
