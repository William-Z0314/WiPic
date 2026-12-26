#!/usr/bin/env php
<?php
/**
 * WiPic PHP Syntax & PHP 7.4 Compatibility Linter
 *
 * Checks every .php file in the repository for:
 *  1. Valid PHP syntax (`php -l`)
 *  2. PHP 8.x-only syntax constructs (mixed, union/intersection types, match, ?->,
 *     readonly, enum, constructor promotion, catch without var, trailing comma in params,
 *     standalone false/true/null/never/static return types)
 *  3. PHP 8.x-only stdlib functions (str_contains, str_starts_with, str_ends_with, etc.)
 *  4. Broken static __DIR__ require/include paths
 *  5. Unconditional fileinfo usage (production server has NO fileinfo extension)
 */

declare(strict_types=1);

$rootDir = realpath(__DIR__ . '/..');
$excludeDirs = ['.git', 'tests', 'vendor', 'node_modules', '.codegraph', '.projectmem', '.trae'];

$phpFiles = [];
$iter = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($rootDir, FilesystemIterator::SKIP_DOTS),
        function ($current) use ($excludeDirs) {
            if ($current->isDir() && in_array($current->getFilename(), $excludeDirs, true)) {
                return false;
            }
            return true;
        }
    )
);

foreach ($iter as $file) {
    if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
        $phpFiles[] = $file->getPathname();
    }
}
sort($phpFiles);

$php8Functions = [
    'str_contains' => 'PHP 8.0 (use strpos !== false)',
    'str_starts_with' => 'PHP 8.0 (use strncmp/strpos === 0)',
    'str_ends_with' => 'PHP 8.0 (use substr)',
    'fdiv' => 'PHP 8.0',
    'get_debug_type' => 'PHP 8.0',
    'get_resource_id' => 'PHP 8.0',
    'preg_last_error_msg' => 'PHP 8.0',
    'array_is_list' => 'PHP 8.1',
    'enum_exists' => 'PHP 8.1',
    'str_decrement' => 'PHP 8.3',
    'str_increment' => 'PHP 8.3',
    'json_validate' => 'PHP 8.3',
    'array_find' => 'PHP 8.4',
    'array_find_key' => 'PHP 8.4',
    'array_any' => 'PHP 8.4',
    'array_all' => 'PHP 8.4',
];

$errors = [];
$warnings = [];
$checked = 0;

function nextSignificant(array $tokens, int $i): ?array
{
    $count = count($tokens);
    for ($j = $i + 1; $j < $count; $j++) {
        $t = $tokens[$j];
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        return [$j, $t];
    }
    return null;
}

function prevSignificant(array $tokens, int $i): ?array
{
    for ($j = $i - 1; $j >= 0; $j--) {
        $t = $tokens[$j];
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        return [$j, $t];
    }
    return null;
}

function tokenLine($tok, int $fallback): int
{
    return is_array($tok) ? (int)$tok[2] : $fallback;
}

function isPhp8TypeToken($tok): bool
{
    if (!is_array($tok)) {
        return false;
    }
    if ($tok[0] === T_STRING) {
        $low = strtolower($tok[1]);
        return in_array($low, ['mixed', 'never', 'false', 'true', 'null'], true);
    }
    return false;
}

foreach ($phpFiles as $filepath) {
    $checked++;
    $rel = ltrim(str_replace($rootDir, '', $filepath), '/');
    $code = file_get_contents($filepath);
    if ($code === false) {
        $errors[] = "{$rel}:0 Failed to read file";
        continue;
    }

    // 0. Reject UTF-8 BOM before <?php (breaks header()/session_start() and JSON parsers)
    if (strncmp($code, "\xEF\xBB\xBF", 3) === 0) {
        $errors[] = "{$rel}:1 UTF-8 BOM detected before <?php (breaks headers/JSON output)";
    }

    // 1. Run `php -l`
    $cmd = 'php -l ' . escapeshellarg($filepath) . ' 2>&1';
    $out = [];
    $rc = 0;
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        $errors[] = "{$rel}:0 Syntax error: " . implode(' | ', $out);
        continue;
    }

    if (trim($code) === '') {
        continue;
    }

    $tokens = token_get_all($code);
    $count = count($tokens);
    $line = 1;

    for ($i = 0; $i < $count; $i++) {
        $t = $tokens[$i];
        if (is_array($t)) {
            $line = $t[2];
            $id = $t[0];
            $text = $t[1];

            // PHP 8.0+ dedicated tokens
            if (defined('T_MATCH') && $id === T_MATCH) {
                $errors[] = "{$rel}:{$line} PHP 8.0+ `match` expression forbidden in PHP 7.4";
            }
            if (defined('T_NULLSAFE_OBJECT_OPERATOR') && $id === T_NULLSAFE_OBJECT_OPERATOR) {
                $errors[] = "{$rel}:{$line} PHP 8.0+ nullsafe operator `?->` forbidden in PHP 7.4";
            }
            if (defined('T_READONLY') && $id === T_READONLY) {
                $errors[] = "{$rel}:{$line} PHP 8.1+ `readonly` keyword forbidden in PHP 7.4";
            }
            if (defined('T_ENUM') && $id === T_ENUM) {
                $errors[] = "{$rel}:{$line} PHP 8.1+ `enum` keyword forbidden in PHP 7.4";
            }

            // PHP 8.0+ functions
            if ($id === T_STRING) {
                $low = strtolower($text);
                if (isset($php8Functions[$low])) {
                    $prev = prevSignificant($tokens, $i);
                    $next = nextSignificant($tokens, $i);
                    $isMethodOrDef = $prev && is_array($prev[1]) && in_array($prev[1][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
                    $isCall = $next && $next[1] === '(';
                    if ($isCall && !$isMethodOrDef) {
                        $errors[] = "{$rel}:{$line} PHP 8-only function `{$text}()` ({$php8Functions[$low]})";
                    }
                }
            }

            // Check function signatures: parameters (mixed, union types, trailing comma, ctor promotion) & return types
            if ($id === T_FUNCTION || $id === T_FN) {
                $next = nextSignificant($tokens, $i);
                $isCtor = false;
                $scanIdx = $i + 1;
                if ($next && is_array($next[1]) && $next[1][0] === T_STRING) {
                    if (strtolower($next[1][1]) === '__construct') {
                        $isCtor = true;
                    }
                    $scanIdx = $next[0] + 1;
                } elseif ($next && $next[1] === '&') {
                    $afterAmp = nextSignificant($tokens, $next[0]);
                    if ($afterAmp && is_array($afterAmp[1]) && $afterAmp[1][0] === T_STRING) {
                        $scanIdx = $afterAmp[0] + 1;
                    }
                }

                // Find opening '('
                $openParen = null;
                for ($j = $scanIdx; $j < $count; $j++) {
                    if ($tokens[$j] === '(') {
                        $openParen = $j;
                        break;
                    }
                    if ($tokens[$j] === '{' || $tokens[$j] === ';') {
                        break;
                    }
                }

                if ($openParen !== null) {
                    $depth = 0;
                    $closeParen = null;
                    $inDefault = false;
                    $lastSigInParams = null;

                    for ($j = $openParen; $j < $count; $j++) {
                        $pt = $tokens[$j];
                        $pLine = tokenLine($pt, $line);
                        if ($pt === '(') {
                            $depth++;
                            continue;
                        }
                        if ($pt === ')') {
                            $depth--;
                            if ($depth === 0) {
                                // Check trailing comma in parameter list (PHP 8.0)
                                if ($lastSigInParams === ',') {
                                    $errors[] = "{$rel}:{$pLine} PHP 8.0+ trailing comma in parameter list forbidden in PHP 7.4";
                                }
                                $closeParen = $j;
                                break;
                            }
                            continue;
                        }
                        if ($depth === 1) {
                            if (is_array($pt) && in_array($pt[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                                continue;
                            }
                            $lastSigInParams = $pt;

                            if ($pt === '=') {
                                $inDefault = true;
                                continue;
                            }
                            if ($pt === ',') {
                                $inDefault = false;
                                continue;
                            }

                            if (!$inDefault) {
                                // Constructor property promotion (PHP 8.0)
                                if ($isCtor && is_array($pt) && in_array($pt[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE], true)) {
                                    $errors[] = "{$rel}:{$pLine} PHP 8.0+ constructor property promotion forbidden in PHP 7.4";
                                }
                                // Union type `|` in parameter type
                                if ($pt === '|') {
                                    $errors[] = "{$rel}:{$pLine} PHP 8.0+ union type `|` in parameter list forbidden in PHP 7.4";
                                }
                                // `mixed` / `false` / `true` / `null` parameter type
                                if (isPhp8TypeToken($pt)) {
                                    $nxt = nextSignificant($tokens, $j);
                                    if ($nxt && (is_array($nxt[1]) && $nxt[1][0] === T_VARIABLE || $nxt[1] === '&' || $nxt[1] === '...' || (is_array($nxt[1]) && $nxt[1][0] === T_ELLIPSIS))) {
                                        $errors[] = "{$rel}:{$pLine} PHP 8.0+ parameter type `{$pt[1]}` forbidden in PHP 7.4";
                                    }
                                }
                            }
                        }
                    }

                    // Check return type after ')'
                    if ($closeParen !== null) {
                        $afterClose = nextSignificant($tokens, $closeParen);
                        // Handle `use (...)` for closures
                        if ($afterClose && is_array($afterClose[1]) && $afterClose[1][0] === T_USE) {
                            $uOpen = nextSignificant($tokens, $afterClose[0]);
                            if ($uOpen && $uOpen[1] === '(') {
                                $uDepth = 0;
                                for ($k = $uOpen[0]; $k < $count; $k++) {
                                    if ($tokens[$k] === '(') $uDepth++;
                                    elseif ($tokens[$k] === ')') {
                                        $uDepth--;
                                        if ($uDepth === 0) {
                                            $afterClose = nextSignificant($tokens, $k);
                                            break;
                                        }
                                    }
                                }
                            }
                        }

                        if ($afterClose && $afterClose[1] === ':') {
                            for ($k = $afterClose[0] + 1; $k < $count; $k++) {
                                $rt = $tokens[$k];
                                $rLine = tokenLine($rt, $line);
                                if ($rt === '{' || $rt === ';' || (is_array($rt) && $rt[0] === T_DOUBLE_ARROW)) {
                                    break;
                                }
                                if ($rt === '|') {
                                    $errors[] = "{$rel}:{$rLine} PHP 8.0+ union return type `|` forbidden in PHP 7.4";
                                }
                                if ($rt === '&') {
                                    $errors[] = "{$rel}:{$rLine} PHP 8.1+ intersection return type `&` forbidden in PHP 7.4";
                                }
                                if (isPhp8TypeToken($rt)) {
                                    $errors[] = "{$rel}:{$rLine} PHP 8.0+ return type `{$rt[1]}` forbidden in PHP 7.4";
                                }
                                if (is_array($rt) && $rt[0] === T_STATIC) {
                                    $errors[] = "{$rel}:{$rLine} PHP 8.0+ `static` return type forbidden in PHP 7.4";
                                }
                            }
                        }
                    }
                }
            }

            // Check `catch (Exception)` without variable (PHP 8.0)
            if ($id === T_CATCH) {
                $open = nextSignificant($tokens, $i);
                if ($open && $open[1] === '(') {
                    $hasVar = false;
                    $cLine = $line;
                    for ($j = $open[0] + 1; $j < $count; $j++) {
                        $ct = $tokens[$j];
                        if ($ct === ')') {
                            break;
                        }
                        if (is_array($ct) && $ct[0] === T_VARIABLE) {
                            $hasVar = true;
                        }
                    }
                    if (!$hasVar) {
                        $errors[] = "{$rel}:{$cLine} PHP 8.0+ non-capturing `catch` without variable forbidden in PHP 7.4";
                    }
                }
            }

            // Check static require/include paths: require_once __DIR__ . '/...'
            if (in_array($id, [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) {
                $n1 = nextSignificant($tokens, $i);
                if ($n1 && is_array($n1[1]) && $n1[1][0] === T_DIR) {
                    $n2 = nextSignificant($tokens, $n1[0]);
                    if ($n2 && $n2[1] === '.') {
                        $n3 = nextSignificant($tokens, $n2[0]);
                        if ($n3 && is_array($n3[1]) && $n3[1][0] === T_CONSTANT_ENCAPSED_STRING) {
                            $n4 = nextSignificant($tokens, $n3[0]);
                            if ($n4 && $n4[1] === ';') {
                                $suffix = substr($n3[1][1], 1, -1);
                                $target = dirname($filepath) . $suffix;
                                if (!file_exists($target)) {
                                    $errors[] = "{$rel}:{$line} Broken static require/include path: __DIR__ . '{$suffix}' -> {$target} does not exist";
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    // Check unguarded finfo usage (production has no fileinfo extension)
    if (preg_match('/new\s+\\\\?finfo\b/i', $code) && !preg_match('/class_exists\s*\(\s*[\'"]finfo[\'"]\s*\)/i', $code)) {
        $warnings[] = "{$rel}:0 Uses `new finfo` without `class_exists('finfo')` guard (no fileinfo in prod)";
    }
    if (preg_match('/\bfinfo_open\s*\(/i', $code) && !preg_match('/function_exists\s*\(\s*[\'"]finfo_open[\'"]\s*\)/i', $code)) {
        $warnings[] = "{$rel}:0 Uses `finfo_open()` without `function_exists('finfo_open')` guard (no fileinfo in prod)";
    }
}

echo "=== WiPic PHP 7.4 Compatibility & Syntax Lint ===\n";
echo "Files checked: {$checked}\n";
if (!empty($warnings)) {
    echo "\nWarnings (" . count($warnings) . "):\n";
    foreach ($warnings as $w) {
        echo "  [WARN] {$w}\n";
    }
}
if (!empty($errors)) {
    echo "\nErrors (" . count($errors) . "):\n";
    foreach ($errors as $e) {
        echo "  [FAIL] {$e}\n";
    }
    exit(1);
}

echo "[PASS] All {$checked} PHP files pass syntax and PHP 7.4 compatibility checks.\n";
exit(0);
