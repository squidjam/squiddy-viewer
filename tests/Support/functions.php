<?php
declare(strict_types=1);

/**
 * Assertion helpers. No framework, in keeping with the project's zero-dependency
 * rule: one counter per outcome, one summary, exit status 1 on any failure.
 */

putenv('VIEWER_TEST_ROOT=' . (getenv('VIEWER_TEST_ROOT') ?: dirname(dirname(__DIR__)) . '/tests/fixtures/root'));

final class ViewerTest
{
    public static string $group = '';
    public static int $pass = 0;
    public static int $fail = 0;
    public static int $skip = 0;
    /** @var list<string> */
    public static array $failures = [];
    /** @var array<string,string> */
    public static array $snippets = [];

    public static function group(string $name): void
    {
        self::$group = $name;
        echo "\n" . $name . "\n" . str_repeat('-', strlen($name)) . "\n";
    }

    public static function ok(string $what, bool $condition, string $detail = ''): void
    {
        if ($condition) {
            self::$pass++;
            echo '  ok   ' . $what . "\n";
            return;
        }
        self::$fail++;
        $line = self::$group . ' / ' . $what . ($detail !== '' ? ' — ' . $detail : '');
        self::$failures[] = $line;
        echo '  FAIL ' . $what . ($detail !== '' ? ' — ' . $detail : '') . "\n";
    }

    public static function same(string $what, $expected, $actual): void
    {
        self::ok(
            $what,
            $expected === $actual,
            'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }

    public static function skip(string $what, string $why): void
    {
        self::$skip++;
        echo '  skip ' . $what . ' (' . $why . ")\n";
    }

    public static function summary(): int
    {
        $total = self::$pass + self::$fail;
        echo "\n" . 'Summary' . "\n" . str_repeat('-', 7) . "\n";
        echo self::$pass . ' passed, ' . self::$fail . ' failed, ' . self::$skip
            . ' skipped (' . $total . " assertions)\n";
        if (self::$fail > 0) {
            echo "\nFailures:\n";
            foreach (self::$failures as $failure) {
                echo '  - ' . $failure . "\n";
            }
            return 1;
        }
        return 0;
    }
}

function group(string $name): void { ViewerTest::group($name); }
function ok(string $what, bool $condition, string $detail = ''): void { ViewerTest::ok($what, $condition, $detail); }
function same(string $what, $expected, $actual): void { ViewerTest::same($what, $expected, $actual); }
function skip(string $what, string $why): void { ViewerTest::skip($what, $why); }
function app_source_here(): string { return app_source(); }

/** Extract a `define('NAME', value);` expression from the source. */
function define_of(string $source, string $name): ?string
{
    if (preg_match("/define\('" . preg_quote($name, '/') . "'\s*,\s*(.*?)\);/s", $source, $m) !== 1) {
        return null;
    }
    $value = trim($m[1]);
    // Strip surrounding quotes from string literals.
    if (preg_match('/^["\'](.*)["\']$/', $value, $qm) === 1) {
        $value = $qm[1];
    }
    return $value;
}

/** Extract a comma-separated PHP array literal of single-quoted strings. */
function string_list(string $literal): array
{
    return preg_replace('/[^a-z0-9]+/', '', strtolower(str_replace(["'", '"', ' '], '', $literal))) === ''
        ? []
        : array_values(array_filter(array_map(
            static fn (string $s): string => trim($s, " \t\n\r\0\x0B'\""),
            explode(',', str_replace(['[', ']'], '', $literal))
        ), static fn (string $s): bool => $s !== ''));
}
